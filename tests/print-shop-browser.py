#!/usr/bin/env python3
"""Creator listing review and immutable print orders through real application routes."""
import importlib.util
import re
from pathlib import Path
from urllib.parse import urlencode, urljoin
from uuid import uuid4

from playwright.sync_api import expect

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('cart_acceptance', ROOT / 'tests/shop-cart-browser.py')
cart = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cart)
store = cart.store


def save_card(studio, title, message):
    builder = studio.frame_locator('#card-maker-frame')
    builder.locator('#panel-text').fill(message)
    studio.locator('#save-card').click()
    studio.locator('#card-name').fill(title)
    studio.locator('#confirm-save-card').click()
    # Saving renders and uploads four full card faces. Wait for persistence,
    # not a previous toast or an arbitrary fast-runner deadline.
    expect(studio.locator('#save-card-dialog')).to_be_hidden(timeout=60000)
    expect(studio.locator('#toast-text')).to_have_text('Card saved to My Cards')
    studio.locator('#my-cards-link').click()
    expect(studio.get_by_role('heading', name=title, exact=True)).to_be_visible(timeout=15000)


def submit(studio, action, title, price, printer='azhottie'):
    studio.get_by_role('button', name=action, exact=True).click()
    form = studio.locator('#shop-listing-dialog')
    form.get_by_label('Listing title').fill(title)
    form.get_by_label('Price (USD)').fill(price)
    form.get_by_label('Description').fill('A folded card from an approved print edition.')
    form.get_by_label('Who prints paid orders?').select_option(printer)
    form.get_by_role('button', name='Submit for Shop review', exact=True).click()
    expect(studio.locator('#toast-text')).to_have_text('Card submitted for Shop review', timeout=60000)
    expect(studio.get_by_text('Awaiting Shop review', exact=True)).to_be_visible()

def publish_card_post(base, app, creator, admin, reader, card, title):
    """Use the real Club post/review actions, never manufacture a published post."""
    def token(context):
        return context.request.get(base+'creative-studio-api.php?action=settings').json()['data']['csrf']
    # The store fixture starts with private profiles; share this disposable model's profile.
    store.sql(app,"INSERT OR IGNORE INTO user_social_profiles(user_id,visibility,bio,specialties,created_at,updated_at) VALUES(101,'members','','',strftime('%Y-%m-%dT%H:%M:%SZ','now'),strftime('%Y-%m-%dT%H:%M:%SZ','now'))")
    store.sql(app,"UPDATE user_social_profiles SET visibility='members' WHERE user_id=101")
    reader_page=reader.new_page()
    reader_page.goto(base+'creator-club.php?creator=101')
    csrf=reader_page.locator('input[name="csrf"]').first.get_attribute('value')
    response=reader.request.post(base+'creator-club-action.php',form={'csrf':csrf,'creator':'101','action':'follow'},
                                 headers={'Accept':'application/json'})
    assert response.ok,response.text()
    reader_page.close()
    revision=store.sql(app,'SELECT revision FROM creative_projects WHERE id=?',(card,))[0]['revision']
    response=creator.request.post(base+'creator-club-action.php',form={
        'csrf':token(creator),'creator':'101','action':'postSave','id':'','revision':'0','postIntent':'submit',
        'title':title,'body':'The pictured print edition','audience':'followers','rights_confirmed':'1',
        'card_id':card,'card_revision':str(revision),
    },headers={'Accept':'application/json'})
    assert response.ok,response.text()
    post=store.sql(app,'SELECT id,revision FROM creator_club_posts WHERE title=?',(title,))[0]
    response=admin.request.post(base+'creator-club-action.php',form={
        'csrf':token(admin),'creator':'101','action':'review','type':'post','id':post['id'],
        'revision':str(post['revision']),'decision':'approve',
    },headers={'Accept':'application/json'})
    assert response.ok,response.text()
    return post['id']


def review(admin_page, base, button, note=''):
    admin_page.goto(base + 'shop-card-reviews.php')
    entry = admin_page.locator('article').filter(has=admin_page.get_by_role('button', name=button, exact=True))
    expect(entry.get_by_role('link', name='Outside proof')).to_be_visible()
    if note:
        entry.get_by_label('Review note').fill(note)
    entry.get_by_role('button', name=button, exact=True).click()
    expect(admin_page.get_by_role('status').filter(has_text='Review saved.')).to_be_visible()


def checkout_session(attempt, intent, cart_checkout=False):
    shipping = attempt['shipping_cents'] if cart_checkout else attempt['shipping_fee_cents']
    metadata = {
        'azh_cart_checkout_id' if cart_checkout else 'azh_attempt_id': attempt['id'],
    }
    return {
        'id': attempt['session_id'], 'mode': 'payment', 'livemode': False,
        'client_reference_id': attempt['id'], 'metadata': metadata, 'currency': 'usd',
        'amount_subtotal': attempt['amount_cents'], 'amount_total': attempt['amount_cents'] + shipping,
        'payment_status': 'paid', 'payment_intent': intent,
        'total_details': {'amount_discount': 0, 'amount_shipping': shipping, 'amount_tax': 0},
    }


def remove_print_tables(app):
    for table in ('creative_print_checkouts', 'creative_print_orders', 'creative_print_products',
                  'creative_print_asset_refs', 'creative_print_editions'):
        store.sql(app, 'DROP TABLE ' + table)


def check_upgrade_isolation(base, app, ids, creator, admin, guest):
    product_url = base + 'shop-product.php?id=' + ids['hoodie']
    for version in (68, 69, 70, 71):
        store.sql(app, 'DROP TABLE creative_post_cards')
        store.sql(app, 'DROP TABLE creative_print_jobs')
        if version < 70:
            remove_print_tables(app)
        if version == 68:
            for table in ('creative_card_products', 'creative_asset_refs', 'creative_card_publications',
                          'creative_projects', 'creative_assets'):
                store.sql(app, 'DROP TABLE ' + table)
        if version == 70:
            store.sql(app, 'DROP TABLE creative_card_publications')
        store.sql(app, 'UPDATE studio_schema SET version=? WHERE id=1', (version,))

        lock = app / 'storage/schema-migration.lock'
        if version != 69:
            lock.unlink()
            lock.mkdir()
        else:
            store.sql(app, "CREATE TRIGGER block_print_upgrade BEFORE UPDATE ON studio_schema WHEN NEW.version=70 "
                           "BEGIN SELECT RAISE(ABORT, 'Fixture database upgrade unavailable'); END")

        try:
            home = guest.request.get(base)
            assert home.status == 200 and 'Shop · AZHottie' in home.text()
            product = guest.request.get(product_url)
            assert product.status == 200 and 'AZHottie Crop Hoodie' in product.text()
            catalog = admin.request.get(base + 'shop-admin.php?edit=' + ids['hoodie'])
            assert catalog.status == 200
            assert ('name="creativeCardId"' in catalog.text()) == (version in (69, 71))

            review_page = admin.request.get(base + 'shop-card-reviews.php')
            assert review_page.status == (200 if version == 71 else 503)
            if version < 71:
                assert 'Print listings are temporarily unavailable' in review_page.text()
            jobs_page = creator.request.get(base + 'shop-print-jobs.php')
            assert jobs_page.status == 503 and 'Print Jobs are temporarily unavailable' in jobs_page.text()
            studio_page = creator.request.get(base + 'creative-studio.php?tool=card')
            settings = creator.request.get(base + 'creative-studio-api.php?action=settings')
            if version in (68, 70):
                assert studio_page.status == 503
                assert settings.status == 503 and settings.json()['error']['code'] == 'creative_upgrade_pending'
            else:
                assert studio_page.status == 200 and settings.status == 200
                csrf = settings.json()['data']['csrf']
                listing = creator.request.post(base + 'creative-studio-api.php?action=list-card', data={},
                                               headers={'X-CSRF-Token': csrf})
                assert listing.status == 503 and listing.json()['error']['code'] == 'creative_upgrade_pending'
                if version == 69:
                    assert not store.sql(app, "SELECT name FROM sqlite_master WHERE name LIKE 'creative_print_%'")
            assert store.sql(app, 'SELECT version FROM studio_schema')[0]['version'] == version
        finally:
            if version != 69:
                lock.rmdir()
            else:
                store.sql(app, 'DROP TRIGGER block_print_upgrade')

        assert guest.request.get(base).status == 200
        assert store.sql(app, 'SELECT version FROM studio_schema')[0]['version'] == 73
        assert store.sql(app, 'SELECT id FROM commerce_products WHERE id=?', (ids['hoodie'],))
    print('Storefront and catalog survive Stillroom upgrade failures and recover on retry: PASS', base, flush=True)


def new_print_job(studio, purpose, quantity, printer, button='Create print job'):
    studio.get_by_role('button', name=button, exact=True).click()
    form = studio.locator('#print-job-dialog')
    form.get_by_label('Purpose').select_option(purpose)
    form.get_by_label('Number of cards').fill(str(quantity))
    form.get_by_label('Who prints this job?').select_option(printer)
    form.get_by_role('button', name='Create job', exact=True).click()
    expect(form).to_be_hidden(timeout=60000)
    expect(studio.locator('#toast-text')).to_have_text('Print job queued', timeout=60000)


def check_local_prints(studio, page, app):
    studio.get_by_role('button', name='Edit Print fixture', exact=True).click()
    studio.get_by_role('button', name='Download print PDF', exact=True).click()
    single = studio.frame_locator('#card-maker-frame')
    expect(single.locator('#print-title')).to_have_text('Print setup')
    with page.expect_download(timeout=60000) as download:
        single.locator('#print-confirm').click()
    assert download.value.suggested_filename.startswith('Folded-')
    proof = download.value.path().read_bytes()
    assert proof.startswith(b'%PDF-1.7') and b'/Count 2 ' in proof

    studio.locator('#my-cards-link').click()
    studio.get_by_role('checkbox', name='Include Print fixture in print batch').check()
    studio.get_by_role('button', name='Print selected (1)', exact=True).click()
    batch = studio.frame_locator('#print-batch-stage iframe')
    expect(batch.locator('#print-title')).to_have_text('Batch print setup')
    expect(batch.locator('#print-summary')).to_contain_text('1 card on 1 sheet')
    with page.expect_download(timeout=60000) as download:
        batch.locator('#print-confirm').click()
    assert download.value.suggested_filename == 'Stillroom-Card-Batch.pdf'
    proof = download.value.path().read_bytes()
    assert proof.startswith(b'%PDF-1.7') and b'/Count 2 ' in proof
    expect(studio.locator('#print-batch-dialog')).to_be_hidden()
    assert not store.sql(app, 'SELECT id FROM creative_print_jobs')


def batch_post(context, base, csrf, action, **fields):
    data = {'csrf': csrf, 'action': action, **fields}
    return context.request.post(base + 'shop-print-batch.php', data=urlencode(data, doseq=True),
                                headers={'Content-Type': 'application/x-www-form-urlencoded'}, max_redirects=0)


def check_manual_print_jobs(studio, page, base, app, creator, admin, buyer, other):
    check_local_prints(studio, page, app)
    new_print_job(studio, 'pre_sale', 12, 'self')
    new_print_job(studio, 'promotion', 25, 'azhottie')
    studio.get_by_role('button', name='Edit Print fixture', exact=True).click()
    new_print_job(studio, 'test', 1, 'self', button='Print card')
    studio.locator('#my-cards-link').click()
    expect(studio.get_by_role('link', name='Print Jobs', exact=True)).to_be_visible()
    jobs = {row['purpose']: row for row in store.sql(app, 'SELECT * FROM creative_print_jobs')}
    assert {key: (row['quantity'], row['print_method'], row['print_state']) for key, row in jobs.items()} == {
        'pre_sale': (12, 'self', 'queued'), 'promotion': (25, 'azhottie', 'queued'), 'test': (1, 'self', 'queued'),
    }
    assert not store.sql(app, 'SELECT id FROM commerce_orders')
    owner_headers = {'X-CSRF-Token': creator.request.get(base + 'creative-studio-api.php?action=settings').json()['data']['csrf']}
    pre_sale = jobs['pre_sale']
    body = {'requestId': pre_sale['id'], 'cardId': pre_sale['card_id'], 'revision': pre_sale['card_revision'],
            'purpose': 'pre_sale', 'quantity': 12, 'printMethod': 'self', 'outside': pre_sale['outside_asset'], 'inside': pre_sale['inside_asset']}
    api = base + 'creative-studio-api.php?action=create-print-job'
    assert creator.request.post(api, headers=owner_headers, data=body).json()['data']['id'] == pre_sale['id']
    assert creator.request.post(api, headers=owner_headers, data={**body, 'quantity': 13}).status == 409
    assert creator.request.post(api, headers=owner_headers, data={**body, 'quantity': 0}).status == 400
    assert len(store.sql(app, 'SELECT id FROM creative_print_jobs')) == 3

    queue = base + 'shop-print-jobs.php'
    self_url = base + 'shop-print-order.php?job=' + pre_sale['id']
    staff_url = base + 'shop-print-order.php?job=' + jobs['promotion']['id']
    proof = creator.request.get(self_url)
    assert proof.ok and proof.headers['content-type'] == 'application/pdf' and b'/Count 2' in proof.body()
    assert admin.request.get(self_url).status == 403
    assert buyer.request.get(self_url).status == 403
    assert other.request.get(self_url).status == 404
    assert pre_sale['id'] not in other.request.get(queue).text()
    assert creator.request.get(staff_url).status == 403 and admin.request.get(staff_url).ok
    assert creator.request.post(queue, form={'source': 'job', 'id': pre_sale['id'], 'state': 'printing', 'expected': 'queued'}).status == 403
    self_batch = uuid4().hex
    csrf = owner_headers['X-CSRF-Token']
    keys = ['job:' + pre_sale['id'], 'job:' + jobs['test']['id']]
    assert batch_post(creator, base, csrf, 'start', id=self_batch, paper='letter', **{'jobs[]': keys}).status == 303
    self_batch_pdf = base + 'shop-print-batch.php?id=' + self_batch + '&download=1'
    assert b'/Count 26 ' in creator.request.get(self_batch_pdf).body()
    assert admin.request.get(self_batch_pdf).status == 404
    assert creator.request.get(self_url).status == 409
    assert batch_post(creator, base, csrf, 'released', id=self_batch).status == 303
    assert creator.request.get(self_url).ok

    owner_page = creator.new_page()
    owner_page.goto(queue)
    owner_entry = owner_page.locator('#job-' + pre_sale['id'])
    expect(owner_entry).to_contain_text('Pre-sale batch · 12 cards')
    expect(owner_entry.get_by_role('link', name='Download print PDF')).to_be_visible()
    for width in (390, 320):
        owner_page.set_viewport_size({'width': width, 'height': 844})
        assert owner_page.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
    owner_entry.get_by_role('button', name='Start printing').click()
    expect(owner_entry).to_contain_text('Printing')
    stale = creator.request.post(queue, form={'csrf': owner_headers['X-CSRF-Token'], 'source': 'job', 'id': pre_sale['id'],
                                            'state': 'printing', 'expected': 'queued'})
    assert stale.status == 409
    owner_entry.get_by_role('button', name='Mark printed').click()
    expect(owner_entry).to_have_count(0)
    test_entry = owner_page.locator('#job-' + jobs['test']['id'])
    test_entry.get_by_role('button', name='Cancel job').click()
    assert creator.request.get(base + 'shop-print-order.php?job=' + jobs['test']['id']).status == 404

    promo_entry = owner_page.locator('#job-' + jobs['promotion']['id'])
    expect(promo_entry.get_by_role('link', name='Download print PDF')).to_have_count(0)
    staff_page = admin.new_page()
    staff_page.goto(queue)
    staff_entry = staff_page.locator('#job-' + jobs['promotion']['id'])
    staff_entry.get_by_role('button', name='Start printing').click()
    staff_entry.get_by_role('button', name='Mark printed').click()
    owner_page.get_by_role('link', name='All jobs', exact=True).click()
    expect(promo_entry).to_contain_text('Printed')
    expect(promo_entry).to_contain_text('by AZHottie staff')
    expect(owner_entry).to_contain_text('Printed')
    expect(test_entry).to_contain_text('Cancelled')
    assert store.sql(app, 'SELECT print_updated_by FROM creative_print_jobs WHERE id=?', (jobs['promotion']['id'],)) == [{'print_updated_by': 100}]
    owner_page.close()
    staff_page.close()
    print('Pre-sale, giveaway and test jobs, retries, print access, progress and mobile layouts: PASS', base, flush=True)
    return self_url, proof.body()


def check_queue_batch(studio, base, app, creator, admin, other, order_id, approved, revised):
    studio.locator('#my-cards-link').click()
    studio.get_by_role('button', name='New card', exact=True).click()
    studio.locator('#card-maker-size').select_option('4x6')
    save_card(studio, 'Batch gift', 'A 4 by 6 promotion')
    studio.get_by_role('button', name='Edit Batch gift', exact=True).click()
    new_print_job(studio, 'promotion', 3, 'azhottie', button='Print card')
    studio.locator('#my-cards-link').click()
    manual = store.sql(app, "SELECT id FROM creative_print_jobs WHERE title='Batch gift'")[0]['id']
    keys = ['order:' + order_id, 'job:' + manual]
    csrf = admin.request.get(base + 'creative-studio-api.php?action=settings').json()['data']['csrf']
    page = admin.new_page()
    page.goto(base + 'shop-print-jobs.php')
    for job_id in (order_id, manual):
        page.locator('#job-' + job_id).get_by_role('checkbox').check()
    page.get_by_label('Paper size').select_option('super-b')
    page.get_by_role('button', name='Preview batch').click()
    expect(page.get_by_role('heading', name='Preview print batch')).to_be_visible()
    expect(page.get_by_text('2 jobs · 4 cards · 2 sheets · Super B', exact=True)).to_be_visible()
    slots = page.locator('.azh-print-sheet-slot')
    expect(slots.filter(has_text='Batch gift')).to_have_count(6)
    page.get_by_label('Sheet number').fill('2')
    page.get_by_role('button', name='Show sheet').click()
    expect(page.get_by_role('heading', name='Sheet 2 of 2')).to_be_visible()
    expect(slots.filter(has_text='Print card fixture')).to_have_count(2)
    for width in (390, 320):
        page.set_viewport_size({'width': width, 'height': 844})
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
    page.get_by_role('button', name='Start batch').click()
    expect(page.get_by_role('heading', name=re.compile(r'^Print batch [a-f0-9]{8}$'))).to_be_visible()
    batch_url = page.url
    batch = batch_url.split('id=')[1]
    params = {'paper': 'super-b', 'limit': '4', 'jobs[]': keys}
    replay = batch_post(admin, base, csrf, 'start', id=batch, **params)
    assert replay.status == 303 and urljoin(base, replay.headers['location']) == batch_url
    conflict = batch_post(admin, base, csrf, 'start', id=uuid4().hex, **params)
    assert conflict.status == 409
    assert other.request.get(batch_url + '&download=1').status == 404
    assert creator.request.get(batch_url).status == 404
    assert admin.request.get(base + 'shop-print-order.php?id=' + order_id).status == 409
    assert batch_post(admin, base, 'invalid', 'printed', id=batch).status == 403

    store.sql(app, "UPDATE commerce_orders SET state='refunded' WHERE id=?", (order_id,))
    assert admin.request.get(batch_url + '&download=1').status == 409
    assert batch_post(admin, base, csrf, 'printed', id=batch).status == 409
    assert store.sql(app, 'SELECT print_state FROM creative_print_jobs WHERE id=?', (manual,)) == [{'print_state': 'batched'}]
    page.reload()
    expect(page.get_by_role('alert')).to_contain_text('A job is no longer available.')
    page.get_by_role('button', name='Release batch').click()
    expect(page.get_by_text('Released', exact=True)).to_be_visible()
    store.sql(app, "UPDATE commerce_orders SET state='paid' WHERE id=?", (order_id,))

    completed = uuid4().hex
    started = batch_post(admin, base, csrf, 'start', id=completed, **params)
    assert started.status == 303, started.text()
    page.goto(urljoin(base, started.headers['location']))
    with page.expect_download(timeout=60000) as download:
        page.get_by_role('link', name='Download batch PDF').click()
    pdf = download.value.path().read_bytes()
    assert b'/Count 4 ' in pdf and b'/MediaBox [0 0 1368 936]' in pdf
    assert approved in pdf and revised not in pdf and pdf.count(b'/Card2 Do') == 2
    assert store.sql(app, 'SELECT print_state FROM creative_print_orders WHERE order_id=?', (order_id,)) == [{'print_state': 'batched'}]
    page.get_by_role('button', name='Mark batch printed').click()
    expect(page.get_by_text('Printed', exact=True)).to_be_visible()
    assert store.sql(app, 'SELECT print_state FROM creative_print_orders WHERE order_id=?', (order_id,)) == [{'print_state': 'printed'}]
    assert store.sql(app, 'SELECT print_state FROM creative_print_jobs WHERE id=?', (manual,)) == [{'print_state': 'printed'}]
    assert batch_post(admin, base, csrf, 'released', id=completed).status == 409
    link = page.get_by_role('link', name='Reprint Job ' + manual[:8]).get_attribute('href')
    reprint = admin.request.get(urljoin(base, link)).body()
    assert b'/Count 2 ' in reprint and reprint.count(b'/Card2 Do') == 2 and approved not in reprint
    print('Mixed-size print batches, frozen paid proofs, printer access, safe release, confirmation and per-job reprints: PASS', base, flush=True)
    page.close()


def check(browser, base, app, ids):

    creator = store.actor(browser, base, 101)
    buyer = store.actor(browser, base, 102)
    admin = store.actor(browser, base, 100)
    store.sql(app, "INSERT OR IGNORE INTO user_roles(user_id,role) VALUES(103,'model')")
    other = store.actor(browser, base, 103)
    guest = browser.new_context()
    check_upgrade_isolation(base, app, ids, creator, admin, guest)
    admin_page = admin.new_page()
    admin_page.goto(base + 'shop-payments.php')
    admin_page.get_by_label('Public site URL', exact=True).fill('https://store.example.invalid/studio')
    admin_page.get_by_label('Stripe secret key', exact=True).fill(store.SECRET)
    admin_page.get_by_label('Webhook signing secret', exact=True).fill(store.SIGNING)
    admin_page.get_by_role('button', name='Save Stripe settings', exact=True).click()

    creator_page = creator.new_page()
    errors = []
    creator_page.on('pageerror', lambda error: errors.append(str(error)))
    creator_page.goto(base + 'creative-studio.php?tool=card')
    studio = creator_page.frame_locator('main iframe')
    studio.get_by_role('button', name='Print card', exact=True).click()
    expect(studio.locator('#toast-text')).to_have_text('Save your card before creating a print job.')
    save_card(studio, 'Print fixture', 'The first print edition')
    card = store.sql(app, "SELECT id FROM creative_projects WHERE kind='card'")[0]['id']
    post = publish_card_post(base, app, creator, admin, buyer, card, 'First print edition post')
    post_url = base+'feed-post.php?origin=club&id='+post
    post_page = buyer.new_page()
    post_page.goto(post_url)
    expect(post_page.locator('[data-post-card-view]')).to_be_visible()
    expect(post_page.locator('[data-card-shop-offer]')).to_have_count(0)
    manual_pdf_url, manual_pdf = check_manual_print_jobs(studio, creator_page, base, app, creator, admin, buyer, other)
    submit(studio, 'List in Shop', 'Print card fixture', '14.00')
    pending = store.sql(app, "SELECT * FROM creative_print_editions WHERE state='pending'")[0]
    proof = base + 'card-print-proof.php?edition=' + pending['id'] + '&sheet=outside'
    assert guest.request.get(proof).status == 404
    assert buyer.request.get(proof).status == 404
    assert admin.request.get(proof).headers['content-type'] == 'image/jpeg'
    assert buyer.request.get(base + 'shop-card-reviews.php', max_redirects=0).status == 403
    assert not store.sql(app, "SELECT id FROM commerce_products WHERE title='Print card fixture'")
    review(admin_page, base, 'Request changes', 'Please update the proposed price.')
    creator_page.reload()
    studio.locator('#my-cards-link').click()
    expect(studio.get_by_text('Shop review · Please update the proposed price.')).to_be_visible()

    submit(studio, 'List in Shop', 'Print card fixture', '16.00')
    studio.get_by_role('button', name='Withdraw listing request', exact=True).click()
    expect(studio.get_by_role('button', name='List in Shop', exact=True)).to_be_enabled()
    submit(studio, 'List in Shop', 'Print card fixture', '16.00')
    review(admin_page, base, 'Approve as draft product')
    binding = store.sql(app, 'SELECT * FROM creative_print_products WHERE card_id=?', (card,))[0]
    product, first = binding['product_id'], binding['edition_id']
    assert store.sql(app, 'SELECT state,price_cents FROM commerce_products WHERE id=?', (product,)) == [
        {'state': 'draft', 'price_cents': 1600},
    ]
    product_url = base + 'shop-product.php?id=' + product
    preview_url = base + 'creator-card.php?print=' + product
    assert guest.request.get(product_url).status == 404
    assert guest.request.get(preview_url).status == 404

    admin_page.goto(base + 'shop-admin.php?edit=' + product)
    editor = admin_page.locator('#shop-product-editor')
    editor.get_by_label('Inventory').select_option('made_to_order')
    editor.get_by_label('Visibility').select_option('active')
    editor.get_by_role('button', name='Save product', exact=True).click()
    expect(admin_page.locator('.azh-store-success')).to_be_visible()
    post_page.reload()
    expect(post_page.locator('[data-card-shop-offer]')).to_contain_text('$16.00 USD')
    buy_link=post_page.get_by_role('link',name='Buy card',exact=True)
    old_offer_url=buy_link.evaluate('(node)=>node.href')
    assert old_offer_url==product_url+'&printEdition='+first
    assert other.request.get(post_url).status==404
    buy_link.click()
    expect(post_page).to_have_url(old_offer_url)
    expect(post_page.locator('input[name="printEdition"]')).to_have_value(first)
    old_checkout=post_page.get_by_role('link',name='Checkout',exact=True).evaluate('(node)=>node.href')
    old_checkout_page=buyer.new_page()
    old_checkout_page.goto(old_checkout)
    expect(old_checkout_page.locator('[data-stripe-checkout]')).to_have_attribute('data-print-edition',first)
    public = guest.new_page()
    public.goto(base + 'shop.php?q=Print+card+fixture')
    tile = public.locator('[data-shop-product]').filter(has=public.get_by_role('heading', name='Print card fixture', exact=True))
    expect(tile.locator('img').first).to_have_attribute('src', re.compile(first + '.*face=front'))
    expect(tile.locator('img').first).to_have_css('object-fit', 'contain')
    public.goto(product_url)
    preview = public.frame_locator('[data-gallery-print-view]')
    expect(preview.locator('#profile-scene')).to_be_visible()
    expect(preview.locator('#profile-3d')).to_have_attribute('aria-pressed', 'true')
    preview.locator('#profile-scene').press('Enter')
    expect(preview.get_by_role('button', name='Open', exact=True)).to_have_attribute('aria-pressed', 'true')
    preview.get_by_role('button', name='Front', exact=True).click()
    preview.locator('#profile-flat').click()
    expect(preview.locator('#profile-flat-view')).to_be_visible()
    first_cover = preview.locator('#profile-flat-view img').first.get_attribute('src')
    for width in (390, 320):
        public.set_viewport_size({'width': width, 'height': 844})
        assert public.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
        assert preview.locator('main').evaluate('main => main.scrollHeight <= innerHeight + 2')
    assert first in first_cover and guest.request.get(urljoin(base, first_cover)).ok
    assert guest.request.get(base + 'creator-card.php?id=' + card).status == 404
    first_proof = admin.request.get(base + 'card-print-proof.php?edition=' + first + '&sheet=outside').body()
    studio.get_by_role('button', name='Publish Print fixture', exact=True).click()
    studio.locator('#studio-publish-confirm').click()
    expect(studio.locator('#studio-publish-dialog')).to_be_hidden()
    public.goto(base + 'creator-card.php?id=' + card)
    expect(public.get_by_role('link', name='Shop print edition')).to_have_attribute('href', re.compile(product))

    csrf = admin.request.get(base + 'creative-studio-api.php?action=settings').json()['data']['csrf']
    headers = {'X-CSRF-Token': csrf}
    start = admin.request.post(base + 'live-api.php?action=start', headers=headers, data={'title': 'Print card launch'})
    assert start.ok, start.text()
    feature = admin.request.post(base + 'commerce-api.php?action=featureLive', headers=headers, data={'productId': product})
    assert feature.ok, feature.text()
    live = buyer.new_page()
    live.goto(base + 'live.php')
    expect(live.get_by_role('link', name='Preview card')).to_have_attribute('href', re.compile('print=' + product))
    live.route('https://checkout.stripe.com/**', lambda route: route.fulfill(
        status=200, content_type='text/html', body='<h1>Isolated Stripe test checkout</h1>'))
    live.get_by_role('button', name='Secure Stripe Checkout', exact=True).click()
    expect(live.get_by_role('heading', name='Isolated Stripe test checkout')).to_be_visible()
    live_attempt = store.sql(app, "SELECT * FROM commerce_checkout_attempts WHERE product_id=? AND channel='live'", (product,))[0]
    assert not store.sql(app, 'SELECT order_id FROM creative_print_orders')
    assert store.sql(app, 'SELECT edition_id FROM creative_print_checkouts WHERE attempt_id=?', (live_attempt['id'],)) == [
        {'edition_id': first},
    ]

    creator_page.reload()
    studio.locator('#my-cards-link').click()
    studio.get_by_role('button', name='Edit Print fixture', exact=True).click()
    save_card(studio, 'Print fixture', 'The revised print edition')
    submit(studio, 'Submit Shop update', 'Print card fixture', '18.00', printer='self')
    review(admin_page, base, 'Approve update')
    revised = store.sql(app, 'SELECT edition_id FROM creative_print_products WHERE product_id=?', (product,))[0]['edition_id']
    assert revised != first
    assert buyer.request.get(old_offer_url).status==409
    assert buyer.request.get(preview_url+'&printEdition='+first).status==409
    assert buyer.request.get(old_checkout).status==409
    assert buyer.request.post(base+'cart.php',form={
        'csrf':post_page.locator('input[name="csrf"]').first.get_attribute('value'),
        'action':'add','requestToken':uuid4().hex,'productId':product,'quantity':'1','printEdition':first,
    }).status==409
    # Even an already open checkout page cannot start a payment for a different edition.
    before=len(store.sql(app,'SELECT id FROM commerce_checkout_attempts'))
    old_checkout_page.get_by_role('button',name='Continue to Stripe',exact=True).click()
    expect(old_checkout_page.locator('[data-checkout-status]')).to_contain_text('edition has changed')
    assert len(store.sql(app,'SELECT id FROM commerce_checkout_attempts'))==before
    old_checkout_page.close()
    post_page.goto(post_url)
    expect(post_page.locator('[data-post-card-view]')).to_be_visible()
    expect(post_page.locator('[data-card-shop-offer]')).to_have_count(0)
    revised_post=publish_card_post(base,app,creator,admin,buyer,card,'Revised print edition post')
    assert guest.request.get(urljoin(base, first_cover)).status == 404
    revised_proof = admin.request.get(base + 'card-print-proof.php?edition=' + revised + '&sheet=outside').body()
    assert revised_proof != first_proof

    single = checkout_session(live_attempt, 'pi_print_live_fixture_v1')
    cart.event(guest, base, 'checkout.session.completed', single)
    cart.event(guest, base, 'checkout.session.completed', single)
    live_order = store.sql(app, 'SELECT id FROM commerce_orders WHERE external_reference=?', ('stripe:' + live_attempt['id'],))
    assert len(live_order) == 1
    order_id = live_order[0]['id']
    download = base + 'shop-print-order.php?id=' + order_id
    assert buyer.request.get(download, max_redirects=0).status == 403
    assert guest.request.get(download, max_redirects=0).status in (302, 303, 403)
    pdf = admin.request.get(download)
    assert pdf.ok and pdf.headers['content-type'] == 'application/pdf'
    assert creator.request.get(download).status == 403 and other.request.get(download).status == 404
    assert first_proof in pdf.body() and revised_proof not in pdf.body()
    admin_page.goto(base + 'commerce.php?tab=orders')
    expect(admin_page.get_by_role('link', name='Download print PDF')).to_have_attribute('href', re.compile(order_id))

    basket = buyer.new_page()
    basket.goto(base+'feed-post.php?origin=club&id='+revised_post)
    expect(basket.locator('[data-card-shop-offer]')).to_contain_text('$18.00 USD')
    basket.get_by_role('link',name='Buy card',exact=True).click()
    expect(basket).to_have_url(product_url+'&printEdition='+revised)
    basket.get_by_role('button', name='Add to cart', exact=True).click()

    def checkout_redirect(route):
        if route.request.method != 'POST' or 'action=checkout' not in (route.request.post_data or ''):
            return route.continue_()
        response = route.fetch(max_redirects=0)
        assert response.status == 303 and response.headers['location'].startswith('https://checkout.stripe.com/')
        route.fulfill(status=200, content_type='text/html', body='<h1>Isolated cart checkout</h1>')

    basket.route('**/cart.php*', checkout_redirect)
    basket.get_by_role('button', name='Continue to Stripe', exact=True).click()
    expect(basket.get_by_role('heading', name='Isolated cart checkout')).to_be_visible()
    cart_attempt = store.sql(app, 'SELECT * FROM shop_cart_checkouts WHERE buyer_id=102')[0]
    creator_page.reload()
    studio.locator('#my-cards-link').click()
    submit(studio, 'Change Shop printer', 'Print card fixture', '18.00')
    review(admin_page, base, 'Approve update')
    cart.event(guest, base, 'checkout.session.completed', checkout_session(cart_attempt, 'pi_print_cart_fixture_v2', True))
    order = store.sql(app, 'SELECT id FROM commerce_orders WHERE provider_payment_id=?', ('pi_print_cart_fixture_v2',))[0]
    assert store.sql(app, 'SELECT edition_id FROM creative_print_orders WHERE order_id=?', (order['id'],)) == [
        {'edition_id': revised},
    ]
    assert store.sql(app, 'SELECT print_state FROM creative_print_orders WHERE order_id=?', (order['id'],)) == [{'print_state': 'queued'}]
    self_sale_pdf = base + 'shop-print-order.php?id=' + order['id']
    assert revised_proof in creator.request.get(self_sale_pdf).body() and admin.request.get(self_sale_pdf).status == 403
    print('Shoppable posts follow approved editions, reject stale actions, and route paid cart orders to the selected printer: PASS',base,flush=True)
    model_jobs = creator.new_page()
    model_jobs.goto(base + 'shop-print-jobs.php')
    self_sale = model_jobs.locator('#job-' + order['id'])
    expect(self_sale).to_contain_text('Paid card order · 1 card')
    expect(self_sale.get_by_role('link', name='Download print PDF')).to_be_visible()
    expect(model_jobs.locator('#job-' + order_id).get_by_role('link', name='Download print PDF')).to_have_count(0)
    self_sale.get_by_role('button', name='Start printing').click()
    self_sale.get_by_role('button', name='Mark printed').click()
    model_jobs.get_by_role('link', name='All jobs', exact=True).click()
    expect(self_sale).to_contain_text('Printed')

    check_queue_batch(studio, base, app, creator, admin, other, order_id, first_proof, revised_proof)
    creator_page.reload()
    studio.locator('#my-cards-link').click()
    creator_page.once('dialog', lambda dialog: dialog.accept())
    studio.get_by_role('button', name='Delete Print fixture', exact=True).click()
    expect(studio.get_by_role('button', name='Delete Print fixture', exact=True)).to_have_count(0)
    assert admin.request.get(download).body() == pdf.body()
    assert creator.request.get(manual_pdf_url).body() == manual_pdf
    assert not errors, errors
    print('Shop and Live orders keep their approved printer and PDF after listing updates and deletion: PASS', base, flush=True)
    for context in (creator, buyer, admin, guest, other):
        context.close()


if __name__ == '__main__':
    store.check = check
    store.run(include_nested=True)
