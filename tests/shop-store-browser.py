#!/usr/bin/env python3
"""Real guest/signup/admin/checkout HTTP journeys with an isolated Stripe fixture.

Provider transport and signed events are fixture data. No real Stripe account or
payment is used. All application forms, APIs, ownership and order writes are real.
"""
import hashlib
import hmac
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
import urllib.parse
import urllib.request

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[1]
OUT = Path(os.environ.get('RUNNER_TEMP', '/tmp')) / 'azh_shop_store_browser'
OUT.mkdir(parents=True, exist_ok=True)
spec = importlib.util.spec_from_file_location('shop_fixture', ROOT / 'tests/shop-homepage-v158-browser.py')
fixture = importlib.util.module_from_spec(spec); spec.loader.exec_module(fixture)
SECRET = 'sk_test_store_acceptance_secret_long'
SIGNING = 'whsec_store_acceptance_signing_long'


def actor(browser, base, identity):
    context = browser.new_context(viewport={'width': 1440, 'height': 1000})
    assert context.request.post(base + '_store-fixture-login.php?id=' + str(identity)).status == 204
    return context


def sql(app, query, args=()):
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        db.row_factory = sqlite3.Row
        return [dict(row) for row in db.execute(query, args)]


def check_hero_links(browser, base):
    with browser.new_context() as context:
        page = context.new_page()
        page.goto(base + 'index.php')
        features = page.get_by_role('navigation', name='Featured AZHottie links')
        links = features.get_by_role('link')
        expect(links).to_have_text(['Watch Episode', 'Watch Live', 'Model Casting'])
        for link, path in zip(links.all(), ('watch.php', 'login.php?return=live.php', 'apply.php')):
            assert link.evaluate('(link) => link.href') == base + path
        for width in (1440, 390, 320):
            page.set_viewport_size({'width': width, 'height': 900})
            hero = page.locator('[data-section=hero]').bounding_box()
            row = features.bounding_box()
            assert abs(row['y'] - hero['y'] - hero['height']) < 2
            boxes = [link.bounding_box() for link in links.all()]
            assert len({round(box['y']) for box in boxes}) == 1
            assert boxes[0]['x'] < boxes[1]['x'] < boxes[2]['x']
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
        features.get_by_role('link', name='Watch Live').click()
        expect(page).to_have_url(base + 'login.php?return=live.php')
        page.get_by_label('Email address', exact=True).fill('store-102@example.invalid')
        page.get_by_label('Password', exact=True).fill('fixture-only-password')
        page.get_by_role('button', name='Sign in', exact=True).click()
        expect(page).to_have_url(base + 'live.php')
    print('Three links below the homepage hero, mobile widths and Live sign-in return: PASS', base, flush=True)


def check(browser, base, app, ids):
    guest = browser.new_context(viewport={'width': 1440, 'height': 1000})
    page = guest.new_page(); errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.goto(base + 'shop.php')
    assert 'SAMPLE · NOT FOR SALE' not in page.content()
    expect(page.locator('[data-shop-product]')).to_have_count(24)
    page.goto(base + 'shop.php?category=apparel#shop-browse')
    assert page.locator('[data-shop-product]').count() >= 2
    assert set(page.locator('[data-shop-product]').evaluate_all('(nodes)=>nodes.map(n=>n.dataset.category)')) == {'apparel'}
    page.goto(base + 'shop.php?category=fitness&q=Catalog+item&sort=price-low#shop-browse')
    expect(page.locator('[data-shop-product]')).to_have_count(24)
    expect(page.locator('#azh-shop-count')).to_have_text('55 products')
    page.route('**/shop.php?**page=2**', lambda route: route.abort(), times=1)
    page.get_by_role('link', name='Load more', exact=True).click()
    expect(page.locator('[data-store-load-status]')).to_contain_text('fetch', ignore_case=True)
    expect(page.locator('[data-shop-product]')).to_have_count(24)
    page.get_by_role('link', name='Load more', exact=True).click()
    expect(page.locator('[data-shop-product]')).to_have_count(48)
    page.get_by_role('link', name='Load more', exact=True).click()
    expect(page.locator('[data-shop-product]')).to_have_count(55)
    prices = page.locator('[data-shop-product]').evaluate_all('(nodes)=>nodes.map(n=>Number(n.dataset.price))')
    assert prices == sorted(prices)
    assert len(set(page.locator('[data-store-item]').evaluate_all('(nodes)=>nodes.map(n=>n.dataset.storeItem)'))) == 55
    assert guest.request.get(base + 'shop.php?category=missing').status == 404
    page.goto(base + 'shop-product.php?id=' + ids['hoodie'])
    expect(page.get_by_role('heading', name='AZHottie Crop Hoodie', exact=True)).to_be_visible()
    page.locator('#azh-shop-current-image').evaluate('(image)=>image.decode()')
    expect(page.locator('.azh-shop-detail-checkout')).to_contain_text('Out of stock')
    for route in ['commerce-checkout-api.php', 'commerce-local-api.php?action=create', 'commerce-shipping-quote-api.php?action=quote']:
        assert guest.request.post(base + route, data={'productId': ids['hoodie']}).status == 401
    print('Guests browse real products; database category/search/sort reach 55 results and Load more retries: PASS', flush=True)

    admin_context = actor(browser, base, 100); admin = admin_context.new_page()
    admin.on('pageerror', lambda error: errors.append(str(error)))
    admin.goto(base + 'shop-payments.php')
    admin.get_by_label('Public site URL', exact=True).fill('https://store.example.invalid/studio')
    admin.get_by_label('Stripe secret key', exact=True).fill(SECRET)
    admin.get_by_label('Webhook signing secret', exact=True).fill(SIGNING)
    admin.get_by_role('button', name='Save Stripe settings', exact=True).click()
    expect(admin.locator('.azh-store-success')).to_be_visible()
    assert SECRET not in admin.content() and SIGNING not in admin.content()
    expect(admin.locator('code').first).to_have_text('https://store.example.invalid/studio/commerce-stripe-webhook.php')
    admin.goto(base + 'shop-admin.php?edit=' + ids['hoodie'])
    form = admin.locator('#shop-product-editor')
    form.get_by_label('On-hand quantity', exact=True).fill('5')
    form.get_by_label('Reason for stock change', exact=True).fill('Actual opening stock received')
    form.get_by_label('Product description', exact=True).fill('<script>window.storeInjected=true</script> Signature comfort')
    form.get_by_role('button', name='Save product', exact=True).click()
    expect(admin.locator('.azh-store-success')).to_be_visible()
    photo = admin.locator('form[enctype="multipart/form-data"]')
    photo.get_by_label('Product photo', exact=True).set_input_files(str(ROOT / 'assets/shop-demo-bottle-v157.webp'))
    photo.get_by_label('Photo description', exact=True).fill('Second product photo')
    photo.get_by_role('button', name='Add photo', exact=True).click()
    expect(admin.locator('.azh-store-image')).to_have_count(2)
    page.reload()
    expect(page.get_by_role('link', name='Sign in to checkout', exact=True)).to_be_visible()
    assert page.evaluate('window.storeInjected === undefined')
    page.get_by_role('button', name='View product photo 2', exact=True).click()
    expect(page.locator('#azh-shop-current-image')).to_have_attribute('alt', 'Second product photo')
    image_url = page.locator('#azh-shop-current-image').get_attribute('src')
    print('Admin edits the real product and inventory, uploads a gallery photo and configures redacted Stripe settings: PASS', flush=True)

    page.get_by_role('link', name='Sign in to checkout', exact=True).click()
    expect(page).to_have_url(__import__('re').compile(r'/login.php\?return='))
    page.get_by_role('link', name='Create an account', exact=True).click()
    page.get_by_label('Display name', exact=True).fill('Store shopper')
    page.get_by_label('Email address', exact=True).fill('new-shopper@example.invalid')
    page.get_by_label('Password', exact=True).fill('acceptance-shopper-password')
    page.get_by_label('I am 18 or older.', exact=True).check()
    page.get_by_role('button', name='Create my account', exact=True).click()
    expect(page).to_have_url(__import__('re').compile(r'/shop-checkout.php\?id=' + ids['hoodie']))
    # Checkout binds its submit handler through a deferred module.
    page.wait_for_load_state('domcontentloaded')
    page.locator('[data-stripe-checkout]').get_by_label('Quantity', exact=True).fill('2')
    page.route('https://checkout.stripe.com/**', lambda route: route.fulfill(status=200, content_type='text/html', body='<h1>Stripe provider test fixture</h1>'))
    page.get_by_role('button', name='Continue to Stripe', exact=True).click()
    expect(page).to_have_url(__import__('re').compile(r'^https://checkout.stripe.com/c/pay/'))
    attempt = sql(app, 'SELECT * FROM commerce_checkout_attempts ORDER BY created_at DESC LIMIT 1')[0]
    assert attempt['buyer_id'] and attempt['amount_cents'] == 9998 and attempt['quantity'] == 2
    assert not sql(app, 'SELECT * FROM commerce_orders WHERE buyer_id=?', (attempt['buyer_id'],))
    page.goto(base + 'shop-orders.php?checkout=' + attempt['id'] + '&paid=1')
    expect(page.locator('.azh-store-order [role=status]')).to_contain_text('Waiting for Stripe payment confirmation')
    expect(page.get_by_role('link', name='Continue payment', exact=True)).to_have_attribute('href', attempt['redirect_url'])
    session = {'id': attempt['session_id'], 'object': 'checkout.session', 'livemode': False, 'mode': 'payment',
               'client_reference_id': attempt['id'], 'metadata': {'azh_attempt_id': attempt['id']},
               'amount_subtotal': 9998, 'amount_total': 9998,
               'total_details': {'amount_tax': 0, 'amount_shipping': 0, 'amount_discount': 0},
               'currency': 'usd', 'payment_status': 'paid', 'payment_intent': 'pi_store_acceptance123456'}
    raw = json.dumps({'id': 'evt_store_acceptance123456', 'object': 'event', 'livemode': False, 'type': 'checkout.session.completed', 'data': {'object': session}}, separators=(',', ':'))
    stamp = str(int(time.time())); signature = 't=' + stamp + ',v1=' + hmac.new(SIGNING.encode(), (stamp + '.' + raw).encode(), hashlib.sha256).hexdigest()
    for _ in range(2):
        response = guest.request.post(base + 'commerce-stripe-webhook.php', data=raw, headers={'Stripe-Signature': signature, 'Content-Type': 'application/json'})
        assert response.status == 200, response.text()
    page.reload()
    expect(page.locator('.azh-store-order [role=status]')).to_contain_text('Payment confirmed')
    assert len(sql(app, 'SELECT * FROM commerce_orders WHERE buyer_id=?', (attempt['buyer_id'],))) == 1
    other_context = actor(browser, base, 103)
    assert other_context.request.get(base + 'shop-orders.php?checkout=' + attempt['id']).status == 404
    print('Signup returns to checkout; owned pending orders require signed payment and duplicate webhooks create one order: PASS', flush=True)

    admin.goto(base + 'shop-categories.php')
    new_category = admin.locator('section').filter(has=admin.get_by_role('heading', name='Add category', exact=True))
    new_category.get_by_label('Category name', exact=True).fill('Wellness')
    new_category.get_by_label('URL name', exact=True).fill('wellness')
    new_category.get_by_role('button', name='Save category', exact=True).click()
    expect(admin.locator('.azh-store-success')).to_be_visible()
    admin.goto(base + 'shop-admin.php?edit=' + ids['hoodie'])
    admin.locator('#shop-product-editor').get_by_label('Category', exact=True).select_option('wellness')
    admin.get_by_role('button', name='Save product', exact=True).click()
    page.goto(base + 'shop.php?category=wellness')
    expect(page.locator('[data-shop-product]')).to_have_count(1)
    sign_in_context = browser.new_context()
    sign_in = sign_in_context.new_page()
    sign_in.goto(base + 'shop-checkout.php?id=' + ids['hoodie'] + '&quantity=2')
    sign_in.get_by_label('Email address', exact=True).fill('store-103@example.invalid')
    sign_in.get_by_label('Password', exact=True).fill('fixture-only-password')
    sign_in.get_by_role('button', name='Sign in', exact=True).click()
    expect(sign_in).to_have_url(__import__('re').compile(r'/shop-checkout.php\?id=' + ids['hoodie'] + '&quantity=2'))
    expect(sign_in.locator('[data-stripe-checkout]').get_by_label('Quantity', exact=True)).to_have_value('2')
    sign_in_context.close()
    admin.goto(base + 'shop-admin.php')
    new_product = admin.locator('#shop-product-editor')
    new_product.get_by_label('Product name', exact=True).fill('Private admin draft')
    new_product.get_by_label('Price (USD)', exact=True).fill('12.95')
    new_product.get_by_label('Category', exact=True).select_option('wellness')
    new_product.get_by_role('button', name='Save product', exact=True).click()
    expect(admin.locator('.azh-store-success')).to_be_visible()
    draft_id = urllib.parse.parse_qs(urllib.parse.urlparse(admin.url).query)['edit'][0]
    assert guest.request.get(base + 'shop-product.php?id=' + draft_id).status == 404
    admin.goto(base + 'shop-admin.php?q=Catalog+item')
    expect(admin.locator('[data-store-item]')).to_have_count(24)
    admin.get_by_role('link', name='Load more', exact=True).click()
    expect(admin.locator('[data-store-item]')).to_have_count(48)
    admin.get_by_role('link', name='Load more', exact=True).click()
    expect(admin.locator('[data-store-item]')).to_have_count(55)
    assert other_context.request.get(base + 'shop-admin.php').status in [303, 403]
    assert admin_context.request.post(base + 'shop-categories.php', form={'action': 'category', 'slug': 'forged'}).status == 403
    for width in [1440, 768, 390, 320]:
        page.set_viewport_size({'width': width, 'height': 900})
        for target, label in [('shop.php?category=wellness', 'shop'), ('shop-product.php?id=' + ids['hoodie'], 'product'), ('shop-checkout.php?id=' + ids['hoodie'], 'checkout'), ('shop-orders.php', 'orders')]:
            page.goto(base + target)
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 2'), (label, width)
            page.screenshot(path=str(OUT / f'{label}-{width}.png'))
        admin.set_viewport_size({'width': width, 'height': 900})
        admin.goto(base + 'shop-admin.php?edit=' + ids['hoodie'])
        assert admin.evaluate('document.documentElement.scrollWidth <= innerWidth + 2'), ('admin', width)
        admin.screenshot(path=str(OUT / f'admin-{width}.png'))
    admin.goto(base + 'shop-categories.php')
    wellness = admin.locator('section').filter(has=admin.get_by_role('heading', name='Wellness', exact=True))
    wellness.get_by_label('Visible in shop', exact=True).uncheck()
    wellness.get_by_role('button', name='Save category', exact=True).click()
    assert guest.request.get(base + 'shop-product.php?id=' + ids['hoodie']).status == 404
    assert guest.request.get(base + 'shop.php?category=wellness').status == 404
    assert guest.request.get(base + image_url).status == 404
    admin.goto(base + 'shop-payments.php')
    admin.get_by_label('Enable Stripe Checkout', exact=True).uncheck()
    admin.get_by_role('button', name='Save Stripe settings', exact=True).click()
    assert SECRET not in admin.content() and SIGNING not in admin.content()
    assert sql(app, 'SELECT state FROM commerce_orders WHERE buyer_id=?', (attempt['buyer_id'],))[0]['state'] == 'paid'
    assert guest.request.post(base + 'commerce-stripe-webhook.php', data=raw, headers={'Stripe-Signature': signature, 'Content-Type': 'application/json'}).status == 200
    assert errors == [], errors
    print('Category CRUD, real assignment, hidden-product access, CSRF/admin permissions and five responsive pages: PASS', flush=True)
    for context in [guest, admin_context, other_context]: context.close()


def run(include_nested=False):
    with tempfile.TemporaryDirectory(prefix='azh-shop-store-') as temp:
        root = Path(temp); app = root / 'www'; fixture.seed(app)
        result = subprocess.run(['php', str(ROOT / 'tests/fixtures/shop-store.php'), str(app)], capture_output=True, text=True, check=True)
        ids = json.loads(result.stdout)
        nested = app / 'studio'; fixture.seed(nested)
        nested_result = subprocess.run(['php', str(ROOT / 'tests/fixtures/shop-store.php'), str(nested)], capture_output=True, text=True, check=True)
        nested_ids = json.loads(nested_result.stdout)
        sessions = root / 'sessions'; sessions.mkdir()
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0)); port = sock.getsockname()[1]
        base = f'http://127.0.0.1:{port}/'
        with (OUT / 'php-server.log').open('w+') as log:
            server = subprocess.Popen(['php', '-d', 'opcache.enable=0', '-d', f'session.save_path={sessions}', '-S', f'127.0.0.1:{port}', '-t', str(app)], stdout=log, stderr=log)
            try:
                for _ in range(100):
                    try: urllib.request.urlopen(base + 'assets/favicon.svg', timeout=1).close(); break
                    except OSError: time.sleep(.05)
                with sync_playwright() as pw:
                    executable = next((shutil.which(name) for name in ['chromium', 'google-chrome', 'chromium-browser'] if shutil.which(name)), None)
                    browser = pw.chromium.launch(executable_path=executable, headless=True, args=['--no-sandbox'])
                    try:
                        check_hero_links(browser, base + 'studio/')
                        check(browser, base, app, ids)
                        if include_nested:
                            check(browser, base + 'studio/', nested, nested_ids)
                        context = browser.new_context()
                        page = context.new_page()
                        page.goto(base + 'studio/shop.php?category=fitness&q=Catalog+item')
                        expect(page.locator('[data-shop-product]')).to_have_count(24)
                        page.get_by_role('link', name='Load more', exact=True).click()
                        expect(page.locator('[data-shop-product]')).to_have_count(48)
                        page.goto(base + 'studio/shop-checkout.php?id=' + nested_ids['hoodie'])
                        expect(page).to_have_url(__import__('re').compile('/studio/login.php'))
                        assert context.request.post(base + 'studio/commerce-checkout-api.php', data={'productId': nested_ids['hoodie']}).status == 401
                        context.close()
                        print('Catalog filtering, Load more and checkout authentication work under a subdirectory: PASS', flush=True)
                    finally: browser.close()
            finally:
                server.terminate()
                try: server.wait(timeout=5)
                except subprocess.TimeoutExpired: server.kill(); server.wait()


if __name__ == '__main__': run()
