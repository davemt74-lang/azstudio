#!/usr/bin/env python3
"""Exercise the member feed and social composers against disposable PHP and SQLite."""
import importlib.util
import json
import os
from pathlib import Path
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.request
from datetime import datetime, timezone
from urllib.parse import parse_qs, urlparse
from uuid import uuid4

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[1]
OUT = Path(os.environ.get('RUNNER_TEMP', '/tmp')) / 'azh_news_feed_browser'
OUT.mkdir(parents=True, exist_ok=True)
spec = importlib.util.spec_from_file_location('shop_fixture', ROOT / 'tests/shop-homepage-v158-browser.py')
fixture = importlib.util.module_from_spec(spec)
spec.loader.exec_module(fixture)


def login(browser, base, actor):
    context = browser.new_context(base_url=base, viewport={'width': 1440, 'height': 1000})
    assert context.request.post(base + '_feed-fixture-login.php?id=' + str(actor)).status == 204
    return context


def csrf(page):
    return page.locator('input[name="csrf"]').first.get_attribute('value')


def club_action(context, base, token, values):
    response = context.request.post(base + 'creator-club-action.php', form={'csrf': token, **values}, headers={'Accept': 'application/json'})
    assert response.status == 200, response.text()
    return response.json()


def post_text(page, base, text):
    assert page.goto(base + 'news-admin.php').status == 200
    page.locator('[name="body"]').fill(text)
    page.get_by_role('button', name='Post', exact=True).click()
    expect(page.get_by_role('status').filter(has_text='Your post is published')).to_be_visible()

def card_offer_fixture(app, owner, card_name, title, price):
    """Seed the catalog side of a disposable fixture; the print-shop suite tests actual review."""
    product, edition = uuid4().hex, uuid4().hex
    now = datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        card, revision, raw = db.execute(
            'SELECT id,revision,payload FROM creative_projects WHERE owner_id=? AND name=?',
            (owner, card_name)).fetchone()
        data = json.loads(raw)
        images = {'faces': {side: data['faces'][side]['$asset'] for side in ('front','left','right','back')}}
        db.execute("""INSERT INTO commerce_products(id,owner_id,title,description,price_cents,checkout_mode,state,created_at,updated_at)
            VALUES(?,100,?,'Fixture printed card',?,'stripe','active',?,?)""", (product,title,price,now,now))
        db.execute("INSERT INTO commerce_product_catalog(product_id,category,updated_at) VALUES(?,'lifestyle',?)",(product,now))
        db.execute("INSERT INTO commerce_product_fulfillment(product_id,stock_mode,updated_at) VALUES(?,'made_to_order',?)",(product,now))
        db.execute("""INSERT INTO creative_print_editions(id,card_id,owner_id,card_revision,title,description,price_cents,print_size,
            images,request_hash,state,created_at) VALUES(?,?,?,?,?,'Fixture printed card',?,?,?,?, 'approved',?)""",
            (edition,card,owner,revision,title,price,data['design']['size'],json.dumps(images),uuid4().hex+uuid4().hex,now))
        db.execute('INSERT INTO creative_print_products(product_id,card_id,edition_id) VALUES(?,?,?)',(product,card,edition))
    return {'product':product,'edition':edition,'title':title}


def expect_card_offer(page, offer, price, button='Buy card', availability='Made to order'):
    row = page.locator('[data-card-shop-offer]').filter(has_text=offer['title'])
    expect(row).to_have_count(1)
    expect(row.locator('.azh-card-shop-price')).to_have_text(price)
    expect(row.locator('.azh-card-shop-availability')).to_have_text(availability)
    link = row.get_by_role('link', name=button, exact=True)
    expect(link).to_be_visible()
    query = parse_qs(urlparse(link.evaluate('(link)=>link.href')).query)
    assert query == {'id':[offer['product']], 'printEdition':[offer['edition']]}
    return link


def check_card_posts(base, app, contexts, pages):
    admin, model, fan = (pages[user] for user in (100, 101, 102))
    for page, name in ((admin, 'Studio saved card'), (model, 'Model saved card')):
        page.goto(base + 'creative-studio.php?tool=card')
        studio = page.frame_locator('main iframe')
        studio.get_by_role('button', name='Save card', exact=True).click()
        studio.locator('#card-name').fill(name)
        studio.locator('#confirm-save-card').click()
        expect(studio.locator('#toast-text')).to_have_text('Card saved to My Cards', timeout=30000)

    admin.goto(base + 'news-admin.php')
    admin.get_by_label('Card', exact=True).check()
    picker = admin.get_by_role('dialog', name='Choose from My Cards')
    expect(picker.get_by_role('button', name='Studio saved card')).to_be_visible()
    expect(picker.get_by_role('button', name='Model saved card')).to_have_count(0)
    picker.get_by_role('button', name='Studio saved card').click()
    admin.locator('[name="body"]').fill('Studio card announcement')
    admin.get_by_role('button', name='Save draft', exact=True).click()
    expect(admin.get_by_text('Your draft is saved.')).to_be_visible()
    expect(admin.locator('[data-post-card-selected]')).to_have_text('Studio saved card')
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        news_id = db.execute("SELECT id FROM news_posts WHERE body='Studio card announcement'").fetchone()[0]
    path = base + 'creator-card.php?origin=news&post=' + news_id
    assert contexts[102].request.get(path).status == 404
    assert contexts[102].request.get(path + '&preview=1').status == 403
    assert contexts[100].request.get(path + '&preview=1').status == 200
    studio_offer = card_offer_fixture(app, 100, 'Studio saved card', 'Studio printed card', 1600)
    preview = contexts[100].request.get(base + 'feed.php?preview=' + news_id)
    assert preview.ok and 'data-post-card-view' in preview.text() and 'data-card-shop-offer' not in preview.text()
    admin.get_by_role('button', name='Post', exact=True).click()
    expect(admin.locator('.azh-news-success')).to_be_visible()
    fan.goto(base + 'feed.php?search=Studio+card+announcement')
    frame = fan.frame_locator('[data-post-card-view]')
    expect(frame.locator('#profile-3d')).to_have_attribute('aria-pressed', 'true')
    expect_card_offer(fan, studio_offer, '$16.00 USD', 'View in shop', 'Made to order · Checkout unavailable')
    payments = contexts[100].new_page()
    payments.goto(base + 'shop-payments.php')
    payments.get_by_label('Public site URL', exact=True).fill('https://store.example.invalid/studio')
    payments.get_by_label('Stripe secret key', exact=True).fill('sk_test_card_post_browser_fixture')
    payments.get_by_label('Webhook signing secret', exact=True).fill('whsec_card_post_browser_fixture')
    payments.get_by_role('button', name='Save Stripe settings', exact=True).click()
    expect(payments.locator('.azh-store-success')).to_be_visible()
    payments.close()
    fan.reload()
    expect_card_offer(fan, studio_offer, '$16.00 USD')
    expect(frame.locator('#profile-face-front img')).to_have_js_property('complete', True)
    frame.locator('#profile-scene').press('Enter')
    expect(frame.get_by_role('button', name='Open', exact=True)).to_have_attribute('aria-pressed', 'true')
    for width in (390, 320):
        fan.set_viewport_size({'width': width, 'height': 844})
        assert fan.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
        assert frame.locator('main').evaluate('main => main.scrollHeight <= innerHeight + 2')
        assert fan.locator('[data-card-shop-offer]').evaluate('(node)=>node.scrollWidth<=node.clientWidth+2')
    fan.goto(base + 'feed-post.php?origin=news&id=' + news_id)
    expect(fan.frame_locator('[data-post-card-view]').locator('#profile-3d')).to_have_attribute('aria-pressed', 'true')
    buy = expect_card_offer(fan, studio_offer, '$16.00 USD')
    buy.click()
    expect(fan.get_by_role('heading', name=studio_offer['title'], exact=True)).to_be_visible()
    expect(fan.frame_locator('[data-gallery-print-view]').locator('#profile-3d')).to_have_attribute('aria-pressed','true')
    expect(fan.locator('input[name="printEdition"]')).to_have_value(studio_offer['edition'])
    checkout = fan.get_by_role('link', name='Checkout', exact=True).evaluate('(link)=>link.href')
    assert parse_qs(urlparse(checkout).query)['printEdition'] == [studio_offer['edition']]
    assert 'data-print-edition="'+studio_offer['edition']+'"' in contexts[102].request.get(checkout).text()
    article_url = base + 'feed.php?post=' + news_id
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        db.execute('UPDATE commerce_products SET price_cents=1850,revision=revision+1 WHERE id=?',(studio_offer['product'],))
        db.execute("UPDATE commerce_product_fulfillment SET stock_mode='tracked',on_hand=0 WHERE product_id=?",(studio_offer['product'],))
    fan.goto(article_url)
    expect_card_offer(fan, studio_offer, '$18.50 USD', 'View in shop', 'Sold out')
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        db.execute("UPDATE commerce_product_fulfillment SET stock_mode='made_to_order' WHERE product_id=?",(studio_offer['product'],))
        home = db.execute('SELECT published_json FROM shop_homepage_settings WHERE id=1').fetchone()[0]
        paused=json.loads(home);paused['storeEnabled']=False
        db.execute('UPDATE shop_homepage_settings SET published_json=? WHERE id=1',(json.dumps(paused),))
    fan.reload()
    expect(fan.locator('[data-card-shop-offer]')).to_have_count(0)
    expect(fan.frame_locator('[data-post-card-view]').locator('#profile-3d')).to_have_attribute('aria-pressed','true')
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        db.execute('UPDATE shop_homepage_settings SET published_json=? WHERE id=1',(home,))
        db.execute("UPDATE shop_categories SET active=0 WHERE slug='lifestyle'")
    fan.reload()
    expect(fan.locator('[data-card-shop-offer]')).to_have_count(0)
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        db.execute("UPDATE shop_categories SET active=1 WHERE slug='lifestyle'")
    fan.reload()
    expect_card_offer(fan, studio_offer, '$18.50 USD')
    admin.goto(base + 'user.php')
    expect_card_offer(admin, studio_offer, '$18.50 USD')
    admin.goto(base + 'news-admin.php')
    print('Studio card offers use live pricing, availability and the existing edition-bound product page; hidden shops and previews keep showcases: PASS',flush=True)

    model.goto(base + 'feed.php')
    model.get_by_role('link', name='Create post').click()
    form = model.get_by_role('dialog', name='Create post').locator('form')
    form.get_by_role('button', name='Choose Card', exact=True).click()
    picker = model.get_by_role('dialog', name='Choose from My Cards')
    expect(picker.get_by_role('button', name='Model saved card')).to_be_visible()
    expect(picker.get_by_role('button', name='Studio saved card')).to_have_count(0)
    picker.get_by_role('button', name='Model saved card').click()
    form.get_by_role('button', name='Club / Subscriptions', exact=True).click()
    expect(form.locator('[name="audience"]')).to_have_value('tier')
    form.locator('[name="tier_id"]').select_option(label='Studio circle')
    form.locator('[name="title"]').fill('A card for the Studio circle')
    form.locator('[name="rights_confirmed"]').check()
    form.get_by_role('button', name='Submit for review').click()
    expect(model.get_by_text('Your post was submitted for review.')).to_be_visible()
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        post_id, revision = db.execute("SELECT id,revision FROM creator_club_posts WHERE title='A card for the Studio circle'").fetchone()
    path = base + 'creator-card.php?origin=club&post=' + post_id
    model_offer = card_offer_fixture(app, 101, 'Model saved card', 'Model printed card', 2300)
    review_html = contexts[100].request.get(base + 'creator-club-admin.php').text()
    assert 'A card for the Studio circle' in review_html and 'data-card-shop-offer' not in review_html
    assert contexts[102].request.get(path).status == 404
    club_action(contexts[100], base, csrf(admin), {'action': 'review', 'creator': '101', 'type': 'post',
                'id': post_id, 'revision': str(revision), 'decision': 'approve'})
    fan.goto(base + 'feed.php?search=A+card+for+the+Studio+circle')
    club_view = fan.frame_locator('[data-post-card-view]')
    expect(club_view.locator('#profile-3d')).to_have_attribute('aria-pressed', 'true')
    expect_card_offer(fan, model_offer, '$23.00 USD')
    face = club_view.locator('#profile-face-front img').get_attribute('src')
    assert contexts[102].request.head(face).status == 200
    assert contexts[103].request.get(path).status == 404
    assert contexts[103].request.get(face, headers={'Range': 'bytes=0-31'}).status == 404
    for route in ('feed.php?search=A+card+for+the+Studio+circle', 'user.php?id=101',
                  'card-storefront.php?user=101','creator-club.php?creator=101','creator-club-workspace.php',
                  'feed-post.php?origin=club&id='+post_id):
        response = contexts[103].request.get(base+route)
        assert model_offer['product'] not in response.text() and 'Model printed card' not in response.text()
    for route in ('creator-club.php?creator=101','creator-club-workspace.php','feed-post.php?origin=club&id='+post_id):
        fan.goto(base+route)
        expect_card_offer(fan, model_offer, '$23.00 USD')
        assert fan.evaluate('document.documentElement.scrollWidth<=innerWidth+2'),route
    fan.goto(base+'card-storefront.php?user=101')
    expect(fan.locator('[data-card-shop-product="'+model_offer['product']+'"]')).to_contain_text('$23.00')
    assert fan.evaluate('document.documentElement.scrollWidth<=innerWidth+2')
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        current_grants = db.execute('SELECT id FROM creator_club_entitlements WHERE fan_id=102 AND creator_id=101 AND revoked_at IS NULL').fetchall()
        db.executemany("UPDATE creator_club_entitlements SET revoked_at='2026-01-01T00:00:00Z' WHERE id=?",current_grants)
    fan.goto(base+'feed.php?search=A+card+for+the+Studio+circle')
    expect(fan.locator('[data-card-shop-offer]')).to_have_count(0)
    assert contexts[102].request.get(path).status==404 and contexts[102].request.head(face).status==404
    for route in ('user.php?id=101','card-storefront.php?user=101'):
        response=contexts[102].request.get(base+route)
        assert model_offer['product'] not in response.text() and 'Model printed card' not in response.text()
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        db.executemany('UPDATE creator_club_entitlements SET revoked_at=NULL WHERE id=?',current_grants)
    wishlist = contexts[101].request.post(base + 'wishlist-action.php', headers={'X-Requested-With': 'fetch'},
        form={'csrf': csrf(model), 'action': 'add', 'list': 'model', 'productId': '2' * 32, 'requestToken': '3' * 32})
    assert wishlist.ok, wishlist.text()
    fan.goto(base + 'user.php?id=101')
    expect(fan.get_by_role('link', name='Wishlist', exact=True)).to_be_visible()
    assert fan.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
    fan.get_by_role('link', name='Posts', exact=True).click()
    expect(fan).to_have_url(base + 'user.php?id=101#profile-posts')
    posts = fan.locator('#profile-posts')
    expect(posts.get_by_role('heading', name='A card for the Studio circle')).to_be_visible()
    expect(posts.frame_locator('[data-post-card-view]').locator('#profile-3d')).to_have_attribute('aria-pressed', 'true')
    expect_card_offer(fan, model_offer, '$23.00 USD')
    assert 'A card for the Studio circle' not in contexts[103].request.get(base + 'user.php?id=101').text()
    model.goto(base + 'user.php')
    card = model.locator('#profile-posts article[data-post-key="club/' + post_id + '"]')
    card.get_by_label('Post options').click()
    delete = card.get_by_role('link', name='Delete post', exact=True)
    victim_url = delete.get_attribute('href')
    assert contexts[102].request.get(victim_url).status == 404
    delete.click()
    expect(model.get_by_role('heading', name='Delete post?')).to_be_visible()
    model.get_by_role('link', name='Cancel').click()
    expect(card).to_be_visible()
    card.get_by_label('Post options').click()
    card.get_by_role('link', name='Delete post', exact=True).click()
    model.get_by_role('button', name='Delete post', exact=True).click()
    expect(card).to_have_count(0)
    assert contexts[102].request.get(path).status == 404
    assert contexts[102].request.head(face).status == 404
    assert contexts[102].request.get(base+'shop-product.php?id='+model_offer['product']).ok
    print('Model card offers across feed, profile, Club and conversation retain tier audience, review and revocation boundaries: PASS',flush=True)
    print('Card catalog, model post modal, protected 3D cards on profiles and author deletion: PASS', flush=True)


def check_basic_feed_and_profiles(base, app, contexts, pages, browser):
    admin, model, fan = (pages[user] for user in (100, 101, 102))
    for page in (admin, model, fan):
        page.goto(base + 'feed.php')
        assert page.locator('.azh-feed-card').count()
        assert page.locator('.azh-feed-toolbar, .azh-feed-aside, .azh-canvas-topline, .azh-news-heading, #azh-agent-dock').count() == 0
    assert fan.get_by_role('link', name='Create post').count() == 0
    admin.locator('#azh-account-menu summary').click()
    account = admin.locator('#azh-account-menu')
    for name in ['My profile', 'Account settings', 'My wishlist', 'My orders', 'Order updates']:
        expect(account.get_by_role('link', name=name, exact=True)).to_be_visible()
        assert admin.locator('#azh-side-navigation').get_by_role('link', name=name, exact=True).count() == 0
    assert account.get_by_role('link', name='Photo Editor & Card Builder').count() == 0
    expect(admin.locator('#azh-side-navigation').get_by_role('link', name='Photo Editor & Card Builder')).to_be_visible()
    create = admin.get_by_role('link', name='Create post')
    create.click()
    dialog = admin.get_by_role('dialog', name='Create post')
    expect(dialog).to_be_visible()
    admin.keyboard.press('Escape')
    expect(dialog).not_to_be_visible()
    expect(create).to_be_focused()
    create.click()
    dialog.locator('[name="title"]').fill('Published from the feed popup')
    dialog.get_by_role('button', name='Post', exact=True).click()
    expect(dialog.get_by_role('alert')).to_contain_text('Write a post')
    expect(dialog.locator('[name="title"]')).to_have_value('Published from the feed popup')
    dialog.locator('[name="body"]').fill('This post was published directly from the feed.')
    dialog.get_by_role('button', name='Post', exact=True).click()
    expect(admin.get_by_role('status').filter(has_text='Your post is published')).to_be_visible()
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        post_id, revision = db.execute("SELECT id,revision FROM news_posts WHERE title='Published from the feed popup'").fetchone()
        db.execute("UPDATE user_social_profiles SET visibility='public' WHERE user_id=101")
    with browser.new_context(viewport={'width': 320, 'height': 844}) as guest:
        guest_page = guest.new_page()
        guest_page.goto(base + 'user.php?id=101')
        expect(guest_page.get_by_role('link', name='Sign in to view posts')).to_be_visible()
        assert guest_page.locator('#profile-posts [data-post-key]').count() == 0
        expect(guest_page.get_by_role('link', name='Wishlist', exact=True)).to_be_visible()
        assert guest_page.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')

    admin.goto(base + 'user.php')
    admin.locator('#azh-member-menu-button').click()
    expect(admin.locator('.azh-floating-sidebar').get_by_role('link', name='News feed')).to_be_visible()
    admin.keyboard.press('Escape')
    expect(admin.locator('.azh-floating-sidebar')).not_to_be_visible()
    profile = admin.locator('#profile-posts')
    expect(profile.get_by_role('heading', name='Published from the feed popup')).to_be_visible()
    keys = profile.locator('[data-post-key]')
    assert keys.count() == 12
    profile.get_by_role('link', name='Load more').click()
    expect(profile.locator('#feed-load-status')).to_have_text('All posts loaded.')
    all_keys = keys.evaluate_all('(posts) => posts.map(post => post.dataset.postKey)')
    assert len(all_keys) > 12 and len(all_keys) == len(set(all_keys))
    form = {'origin': 'news', 'id': post_id, 'revision': str(revision), 'returnTo': 'profile'}
    assert contexts[100].request.post(base + 'post-delete.php', form=form).status == 403
    assert contexts[102].request.post(base + 'post-delete.php', form={**form, 'csrf': csrf(fan)}).status == 403
    post = profile.locator('article[data-post-key="news/' + post_id + '"]')
    post.get_by_label('Post options').click()
    post.get_by_role('link', name='Delete post', exact=True).click()
    admin.get_by_role('button', name='Delete post', exact=True).click()
    expect(post).to_have_count(0)
    assert contexts[102].request.get(base + 'feed.php?post=' + post_id).status == 404
    assert contexts[100].request.get(base + 'news-admin.php?edit=' + post_id).status == 404
    print('Feed-only landing, menus, popup validation, profile pagination and authorized post deletion: PASS', flush=True)


def check_feed(browser, base, app, seeded, clip):
    contexts = {actor: login(browser, base, actor) for actor in [100, 101, 102, 103]}
    pages = {actor: context.new_page() for actor, context in contexts.items()}
    errors = []
    for actor, page in pages.items():
        page.on('pageerror', lambda error: errors.append(str(error)))
        assert page.goto(base).status == 200
        assert page.url == base + 'feed.php'
        expect(page.locator('h1')).to_have_text('Your news feed.')
        expect(page.locator('[data-module="interviews"]')).to_be_visible()
        expect(page.locator('[data-module="ai-edits"]')).to_be_visible()
        expect(page.locator('[data-module="model-videos"]')).to_be_visible()
        assert 'PRIVATE_' not in page.content()
        clubs = page.locator('[data-module="creator-club"]')
        assert clubs.count() == (0 if actor == 103 else 2)
        assert contexts[actor].request.get(base + 'feed.php?preview=' + seeded['draft']).status == (200 if actor == 100 else 403)
    guest = browser.new_context()
    assert guest.request.get(base).text().find('<title>Shop · AZHottie</title>') >= 0
    assert guest.request.get(base + 'feed.php', max_redirects=0).status == 303
    assert guest.request.get(base + 'news-media.php?id=' + seeded['news']).status == 401
    guest.close()

    fan = pages[102]
    initial = fan.locator('[data-post-key]').evaluate_all('(nodes)=>nodes.map(node=>node.dataset.postKey)')
    assert len(initial) == 12
    post_text(pages[100], base, 'A new post between feed requests')
    fan.route('**/feed.php?**cursor=**', lambda route: route.abort(), times=1)
    fan.get_by_role('link', name='Load more', exact=True).click()
    expect(fan.locator('#feed-load-status')).to_contain_text('fetch', ignore_case=True)
    expect(fan.get_by_role('link', name='Load more', exact=True)).to_be_visible()
    fan.get_by_role('link', name='Load more', exact=True).click()
    expect(fan.locator('#feed-load-status')).to_have_text('All posts loaded.')
    keys = fan.locator('[data-post-key]').evaluate_all('(nodes)=>nodes.map(node=>node.dataset.postKey)')
    assert len(keys) > len(initial) and len(keys) == len(set(keys))
    assert keys[:12] == initial
    assert fan.url == base + 'feed.php'
    print('All account roles, source tags, draft boundaries and Load more retry without duplicate posts: PASS', flush=True)

    admin = pages[100]
    post_text(admin, base, '<script>window.feedInjection=true</script> Social caption')
    fan.goto(base + 'feed.php?search=Social+caption')
    assert fan.locator('.azh-feed-card').count() == 1
    assert fan.evaluate('window.feedInjection === undefined')
    expect(fan.locator('.azh-feed-excerpt')).to_contain_text('<script>')

    admin.goto(base + 'news-admin.php')
    admin.get_by_label('Photo', exact=True).check()
    admin.locator('[name="body"]').fill('Studio photo caption')
    admin.locator('[name="cover"]').set_input_files(str(ROOT / 'assets/shop-editorial-hero-v157.webp'))
    admin.locator('[name="cover_alt"]').fill('Studio photo')
    admin.get_by_role('button', name='Post', exact=True).click()
    expect(admin.locator('.azh-news-success')).to_be_visible()
    fan.goto(base + 'feed.php?search=Studio+photo+caption')
    image = fan.locator('.azh-feed-card img')
    expect(image).to_be_visible()
    image.evaluate('(image)=>image.decode()')
    photo_url = image.get_attribute('src')
    assert contexts[102].request.head(photo_url).status == 200
    admin.get_by_role('button', name='Unpublish', exact=True).click()
    fan.reload()
    assert fan.locator('.azh-feed-card').count() == 0
    assert contexts[102].request.get(photo_url).status == 404

    admin.goto(base + 'news-admin.php')
    admin.get_by_label('Video', exact=True).check()
    admin.locator('[name="body"]').fill('A video from the studio')
    admin.locator('#post-video-upload').set_input_files(str(clip))
    expect(admin.locator('#post-upload-status')).to_have_text('Video ready to post.', timeout=30000)
    admin.get_by_role('button', name='Post', exact=True).click()
    expect(admin.locator('.azh-news-success')).to_be_visible()
    fan.goto(base + 'feed.php?search=A+video+from+the+studio')
    video = fan.locator('.azh-feed-card video')
    expect(video).to_be_visible()
    video.evaluate('(video)=>video.play()')
    expect(video).to_have_js_property('paused', False)
    video_url = video.get_attribute('src')
    media_response = contexts[102].request.get(video_url, headers={'Range': 'bytes=0-9'})
    assert media_response.status == 206 and len(media_response.body()) == 10
    print('Admin text/photo/video posting, escaped captions, real playback, byte ranges and unpublish: PASS', flush=True)
    check_card_posts(base, app, contexts, pages)

    model = pages[101]
    model.goto(base + 'creator-club.php')
    model.locator('#club-new-post').evaluate('(node)=>node.open=true')
    composer = model.locator('#club-new-post form')
    composer.locator('[name="title"]').fill('Model photo moment')
    composer.locator('[name="photo"]').set_input_files(str(ROOT / 'assets/shop-editorial-hero-v157.webp'))
    composer.locator('[name="photo_alt"]').fill('Model shared photo')
    composer.locator('[name="rights_confirmed"]').check()
    composer.get_by_role('button', name='Submit for review').click()
    expect(model).to_have_url(base + 'creator-club.php?creator=101&done=1')
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        post_id, revision = db.execute("SELECT id,revision FROM creator_club_posts WHERE title='Model photo moment'").fetchone()
    photo_private = base + 'creator-club-media.php?post=' + post_id + '&type=photo'
    assert contexts[102].request.get(photo_private).status == 404
    assert 'Model photo moment' not in contexts[100].request.get(base + 'feed.php').text()
    club_action(contexts[100], base, csrf(admin), {'action': 'review', 'creator': '101', 'type': 'post', 'id': post_id, 'revision': str(revision), 'decision': 'approve'})
    fan.goto(base + 'feed.php?source=club')
    post = fan.locator('[data-post-id="' + post_id + '"]')
    expect(post.locator('img')).to_be_visible()
    post.locator('img').evaluate('(image)=>image.decode()')
    for method in ['get', 'head']:
        response = getattr(contexts[103].request, method)(photo_private, headers={'Range': 'bytes=0-9'})
        assert response.status == 404
    club_action(contexts[100], base, csrf(admin), {'action': 'revoke_access', 'id': seeded['grant'], 'confirmed': '1'})
    fan.reload()
    assert 'Exclusive tier update' not in fan.content()
    club_action(contexts[102], base, csrf(fan), {'action': 'unfollow', 'creator': '101'})
    fan.reload()
    assert fan.locator('[data-module="creator-club"]').count() == 0
    assert contexts[102].request.get(photo_private).status == 404
    print('Model photo submission/review, fan visibility and revoked access for images, HEAD and ranges: PASS', flush=True)

    admin.goto(base + 'news-admin.php')
    admin.get_by_label('Product', exact=True).check()
    admin.locator('[name="body"]').fill('Our featured product today')
    admin.locator('[name="product_id"]').select_option('1' * 32)
    admin.get_by_role('button', name='Post', exact=True).click()
    expect(admin.locator('.azh-news-success')).to_be_visible()
    fan.goto(base + 'feed.php?source=products')
    expect(fan.locator('[data-module="products"]')).to_be_visible()
    expect(fan.get_by_role('link', name='View product', exact=True)).to_be_visible()
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        db.execute("UPDATE commerce_products SET state='draft' WHERE id=?", ('1' * 32,))
    fan.reload()
    assert fan.locator('.azh-feed-card').count() == 0

    check_basic_feed_and_profiles(base, app, contexts, pages, browser)
    for width in [1440, 768, 390, 320]:
        for actor, route in [(100, 'news-admin.php'), (101, 'feed.php'), (102, 'feed.php')]:
            page = pages[actor]
            page.set_viewport_size({'width': width, 'height': 900})
            page.goto(base + route)
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 2'), (route, width)
            if actor == 101:
                page.get_by_role('link', name='Create post').click()
                modal = page.get_by_role('dialog', name='Create post')
                expect(modal.get_by_role('button', name='Club / Subscriptions')).to_be_visible()
                assert modal.evaluate('(node) => node.scrollWidth <= node.clientWidth + 2')
                modal.get_by_role('button', name='Close', exact=True).click()
            page.screenshot(path=str(OUT / f'{actor}-{width}.png'))
    assert errors == [], errors
    print('Current product eligibility and responsive feed/composer at 1440, 768, 390 and 320 pixels: PASS', flush=True)
    for context in contexts.values():
        context.close()


def run():
    with tempfile.TemporaryDirectory(prefix='azh-news-feed-') as temp:
        root = Path(temp)
        app = root / 'www'
        fixture.seed(app)
        result = subprocess.run(['php', str(ROOT / 'tests/news-feed.php'), str(app)], capture_output=True, text=True, check=True)
        seeded = json.loads(result.stdout)
        nested = app / 'studio'
        fixture.seed(nested)
        subprocess.run(['php', str(ROOT / 'tests/news-feed.php'), str(nested)], capture_output=True, text=True, check=True)
        clip = root / 'clip.webm'
        subprocess.run(['ffmpeg', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=c=pink:s=160x90:r=10',
                        '-t', '1', '-c:v', 'libvpx', '-an', str(clip)], check=True)
        sessions = root / 'sessions'
        sessions.mkdir()
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            port = sock.getsockname()[1]
        base = f'http://127.0.0.1:{port}/'
        with (OUT / 'php-server.log').open('w+') as log:
            server = subprocess.Popen(['php', '-d', f'session.save_path={sessions}', '-S',
                                       f'127.0.0.1:{port}', '-t', str(app)], stdout=log, stderr=log)
            try:
                for _ in range(100):
                    try:
                        urllib.request.urlopen(base + 'assets/favicon.svg', timeout=1).close()
                        break
                    except OSError:
                        time.sleep(.05)
                with sync_playwright() as pw:
                    executable = next((shutil.which(name) for name in ['chromium', 'google-chrome', 'chromium-browser'] if shutil.which(name)), None)
                    browser = pw.chromium.launch(executable_path=executable, headless=True, args=['--no-sandbox'])
                    try:
                        check_feed(browser, base, app, seeded, clip)
                        context = login(browser, base + 'studio/', 101)
                        page = context.new_page()
                        page.goto(base + 'studio/')
                        assert page.url == base + 'studio/feed.php'
                        page.get_by_role('link', name='Load more', exact=True).click()
                        expect(page.locator('#feed-load-status')).to_have_text('All posts loaded.')
                        assert page.url == base + 'studio/feed.php'
                        context.close()
                        print('Signed-in landing and Load more under a subfolder installation: PASS', flush=True)
                    finally:
                        browser.close()
            finally:
                server.terminate()
                try:
                    server.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    server.kill()
                    server.wait()


if __name__ == '__main__':
    run()
