#!/usr/bin/env python3
"""AZHottie authoring, card publication, commerce and membership acceptance."""
import hashlib
import hmac
import importlib.util
import json
from pathlib import Path
import re
import subprocess
import time

from playwright.sync_api import expect

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('creative_shop', ROOT / 'tests/shop-store-browser.py')
store = importlib.util.module_from_spec(spec)
spec.loader.exec_module(store)


def php_fixture(app, source, *arguments):
    script = app / '_creative-qa.php'
    script.write_text("<?php require __DIR__.'/includes/bootstrap.php';\n" + source)
    try:
        result = subprocess.run(['php', str(script), *arguments], cwd=app, capture_output=True, text=True)
        assert result.returncode == 0, result.stdout + result.stderr
        return json.loads(result.stdout) if result.stdout else None
    finally:
        script.unlink()


def publish(workspace, name, club_post=None, protect=False):
    workspace.locator('#my-cards-link').click()
    workspace.get_by_role('button', name='Publish ' + name, exact=True).click()
    dialog = workspace.locator('#studio-publish-dialog')
    expect(dialog).to_be_visible()
    if club_post:
        dialog.locator('#studio-publish-post').select_option(club_post)
    if protect:
        dialog.locator('#studio-publish-protect').check()
        dialog.locator('#studio-publish-password').fill('fixture-unlock-123')
    dialog.locator('#studio-publish-confirm').click()
    expect(dialog).to_be_hidden()
    expect(workspace.get_by_role('button', name='Copy card link for ' + name)).to_be_visible()


def check(browser, base, app, ids):
    club_post = php_fixture(app, """
    az_social_save(['revision'=>0,'visibility'=>'public','handle'=>'card-fixture-model'],101);
    az_shop_payment_settings_write(['stripe_enabled'=>true,'stripe_secret_key'=>$argv[1],'stripe_webhook_secret'=>$argv[2],
        'public_base_url'=>'https://store.example.invalid','stripe_allow_live'=>false,'stripe_automatic_tax'=>false]);
    $draft=az_creator_club_save_post(az_account_user(101),['title'=>'Card Club update'],false);
    echo json_encode($draft['id']);
    """, store.SECRET, store.SIGNING)
    movie = app / 'storage' / 'creative-fixture.mp4'
    subprocess.run(['ffmpeg', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', 'color=size=128x72:rate=10',
                    '-t', '0.5', '-an', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', str(movie)], check=True)

    creator = store.actor(browser, base, 101)
    second_device = store.actor(browser, base, 101)
    customer = store.actor(browser, base, 102)
    admin = store.actor(browser, base, 100)
    guest = browser.new_context()
    errors = []
    photo = creator.new_page()
    photo.on('pageerror', lambda error: errors.append(str(error)))
    photo.goto(base + 'my-media.php')
    photo.get_by_role('link', name='Photo Editor', exact=True).click()
    workspace = photo.frame_locator('main iframe')
    expect(workspace.locator('#open')).to_be_visible()
    workspace.locator('#file-input').set_input_files(str(ROOT / 'assets/shop-demo-bottle-v157.webp'))
    expect(workspace.locator('#save')).to_be_enabled()
    workspace.locator('#add-layer').click()
    with photo.expect_file_chooser() as chooser:
        workspace.locator('#add-image').click()
    chooser.value.set_files(str(ROOT / 'assets/shop-demo-lounge-v157.webp'))
    expect(workspace.locator('#layer-list .layer-row')).to_have_count(2)
    workspace.locator('#photo-name').fill('Account photo')
    workspace.locator('#save').click()
    expect(workspace.locator('#toast-text')).to_have_text('Saved to Saved Photos')
    photo_id = store.sql(app, "SELECT id FROM creative_projects WHERE kind='photo'")[0]['id']
    private_asset = store.sql(app, 'SELECT preview_asset FROM creative_projects WHERE id=?', (photo_id,))[0]['preview_asset']
    assert customer.request.get(base + 'creative-studio-api.php?action=project&id=' + photo_id).status == 403
    assert guest.request.get(base + 'creative-media.php?id=' + private_asset).status == 401
    assert creator.request.post(base + 'creative-studio-api.php?action=delete', data={'id': photo_id, 'revision': 1}).status == 403

    build = second_device.new_page()
    build.on('pageerror', lambda error: errors.append(str(error)))
    build.goto(base + 'creative-studio.php?tool=card')
    studio = build.frame_locator('main iframe')
    studio.locator('#saved-link').click()
    studio.get_by_role('button', name='Edit Account photo').click()
    expect(studio.locator('#layer-list .layer-row')).to_have_count(2)
    studio.locator('#card-maker-link').click()
    builder = studio.frame_locator('#card-maker-frame')
    builder.locator('#panel-plugin').select_option('collage')
    builder.locator('#collage-photos [data-studio-photo]').click()
    studio.get_by_role('button', name='Account photo', exact=True).click()
    expect(studio.locator('#studio-photo-dialog')).to_be_hidden()
    builder.locator('#edit-collage').click()
    builder.locator('#canvas-video').click()
    with build.expect_file_chooser() as chooser:
        builder.locator('#pick-tile-video').click()
    chooser.value.set_files(str(movie))
    expect(builder.locator('#tile-video-file')).to_have_text(movie.name)
    builder.locator('#tile-video-form').get_by_role('button', name='Apply', exact=True).click()
    expect(builder.locator('#tile-video-dialog')).to_be_hidden()
    editor_frame = next(frame for frame in build.frames if frame.url == 'about:srcdoc')
    assert editor_frame.evaluate('captureCardVideos().clips.length') == 1, errors
    studio.locator('#save-card').click()
    studio.locator('#card-name').fill('Studio print card')
    studio.locator('#confirm-save-card').click()
    expect(studio.locator('#toast-text')).to_contain_text('Card saved')
    card = store.sql(app, "SELECT id,payload FROM creative_projects WHERE kind='card'")[0]
    card_id = card['id']
    clip_id = json.loads(card['payload'])['media']['clips'][0]['id']
    card_url = base + 'creator-card.php?id=' + card_id
    assert guest.request.get(card_url).status == 404
    publish(studio, 'Studio print card', protect=True)

    public = guest.new_page()
    public.on('pageerror', lambda error: errors.append(str(error)))
    public.goto(card_url)
    expect(public.get_by_role('heading', name='Studio print card')).to_be_visible()
    expect(public.locator('#profile-3d')).to_have_attribute('aria-pressed', 'true')
    public.locator('#profile-flat').click()
    expect(public.locator('#profile-flat-view')).to_be_visible()
    for width in (390, 320):
        public.set_viewport_size({'width': width, 'height': 844})
        assert public.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
    stream = base + 'creative-media.php?card=' + card_id + '&clip=' + clip_id
    assert guest.request.get(stream, headers={'Range': 'bytes=0-31'}).status == 404
    public.locator('#profile-flat-view .profile-hotspot').first.click()
    expect(public.get_by_label('Video password', exact=True)).to_be_visible()
    public.get_by_label('Video password', exact=True).fill('incorrect')
    public.get_by_role('button', name='Unlock video').click()
    expect(public.locator('#profile-video-status')).to_contain_text('correct video password')
    public.get_by_label('Video password', exact=True).fill('fixture-unlock-123')
    public.get_by_role('button', name='Unlock video').click()
    expect(public.locator('#profile-video-player video')).to_be_visible()
    assert guest.request.get(stream, headers={'Range': 'bytes=0-31'}).status == 206
    anonymous = browser.new_context()
    assert anonymous.request.get(stream).status == 404
    anonymous.close()

    public.goto(base + 'user.php?id=101#profile-cards')
    expect(public.locator('#profile-cards').get_by_role('link', name='Studio print card')).to_be_visible()
    public.get_by_role('link', name='View all cards').click()
    expect(public.get_by_role('link', name='Studio print card')).to_be_visible()

    staff_page = admin.new_page()
    product = ids['hoodie']
    staff_page.goto(base + 'shop-admin.php?edit=' + product)
    form = staff_page.locator('#shop-product-editor')
    form.locator('[name=creativeCardId]').fill(card_url)
    form.get_by_label('On-hand quantity', exact=True).fill('5')
    form.get_by_label('Reason for stock change', exact=True).fill('Card acceptance fixture')
    form.get_by_role('button', name='Save product', exact=True).click()
    expect(staff_page.locator('.azh-store-success')).to_be_visible()
    public.goto(base + 'shop-product.php?id=' + product)
    expect(public.get_by_role('link', name='Preview card in flat or 3D view')).to_have_attribute('href', re.compile('creator-card.php.*' + card_id))
    public.get_by_role('link', name='Preview card in flat or 3D view').click()
    expect(public.get_by_role('link', name='Shop this card')).to_be_visible()

    csrf = admin.request.get(base + 'creative-studio-api.php?action=settings').json()['data']['csrf']
    headers = {'X-CSRF-Token': csrf}
    start = admin.request.post(base + 'live-api.php?action=start', headers=headers, data={'title': 'Card launch'})
    assert start.ok, start.text()
    room = start.json()['data']['room']['id']
    pin = admin.request.post(base + 'commerce-api.php?action=featureLive', headers=headers, data={'productId': product})
    assert pin.ok, pin.text()
    live = customer.new_page()
    live.on('pageerror', lambda error: errors.append(str(error)))
    live.goto(base + 'live.php')
    expect(live.get_by_role('link', name='Preview card')).to_have_attribute('href', re.compile(card_id))
    live.route('https://checkout.stripe.com/**', lambda route: route.fulfill(status=200, content_type='text/html', body='<h1>Payment fixture</h1>'))
    live.get_by_role('button', name='Secure Stripe Checkout', exact=True).click()
    expect(live.get_by_role('heading', name='Payment fixture')).to_be_visible()
    order = store.sql(app, 'SELECT * FROM commerce_checkout_attempts WHERE buyer_id=102')[0]
    assert order['channel'] == 'live' and order['source_ref'] == room and order['product_id'] == product
    paid = {'id': order['session_id'], 'object': 'checkout.session', 'mode': 'payment', 'livemode': False,
            'client_reference_id': order['id'], 'metadata': {'azh_attempt_id': order['id']}, 'currency': 'usd',
            'amount_subtotal': order['amount_cents'], 'amount_total': order['amount_cents'], 'payment_status': 'paid',
            'payment_intent': 'pi_creative_studio_browser_fixture', 'total_details': {'amount_discount': 0, 'amount_shipping': 0, 'amount_tax': 0}}
    event = json.dumps({'id': 'evt_creative_studio_browser_fixture', 'object': 'event', 'livemode': False,
                        'type': 'checkout.session.completed', 'data': {'object': paid}}, separators=(',', ':'))
    stamp = str(int(time.time()))
    signature = hmac.new(store.SIGNING.encode(), (stamp + '.' + event).encode(), hashlib.sha256).hexdigest()
    result = guest.request.post(base + 'commerce-stripe-webhook.php', data=event, headers={
        'Stripe-Signature': 't=' + stamp + ',v1=' + signature, 'Content-Type': 'application/json'})
    assert result.ok, result.text()
    assert len(store.sql(app, 'SELECT id FROM commerce_orders WHERE buyer_id=102 AND product_id=?', (product,))) == 1

    studio.get_by_role('button', name='Republish Studio print card').click()
    studio.locator('#studio-publish-post').select_option(club_post)
    studio.locator('#studio-publish-confirm').click()
    expect(studio.locator('#studio-publish-dialog')).to_be_hidden()
    assert guest.request.get(card_url).status == 404
    assert guest.request.get(stream).status == 404
    assert customer.request.get(card_url).status == 404
    assert not guest.request.get(base + 'shop-product.php?id=' + product).text().count('Preview card in flat or 3D view')
    php_fixture(app, """
    $model=az_account_user(101);$admin=az_account_user(100);
    $p=az_creator_club_post_row($argv[1],$model);
    $draft=az_creator_club_save_post($model,['id'=>$p['id'],'revision'=>$p['revision'],'title'=>$p['title'],'rightsConfirmed'=>true],true);
    az_creator_club_review($admin,'post',$draft['id'],$draft['revision'],'approve');
    az_creator_club_follow(az_account_user(102),101,true);
    """, club_post)
    member = customer.new_page()
    member.goto(base + 'creator-club.php?creator=101')
    member.get_by_role('link', name='Studio print card · View card').click()
    expect(member.get_by_role('heading', name='Studio print card')).to_be_visible()
    assert guest.request.get(card_url).status == 404
    php_fixture(app, 'az_creator_club_follow(az_account_user(102),101,false);')
    assert customer.request.get(card_url).status == 404
    assert customer.request.get(stream).status == 404
    assert not errors, errors
    print('Account photo layers and card saves, password-protected uploads, model profile, product link, signed live purchase and Club revocation: PASS', base, flush=True)
    for context in [creator, second_device, customer, admin, guest]:
        context.close()


if __name__ == '__main__':
    store.check = check
    store.run(include_nested=True)
