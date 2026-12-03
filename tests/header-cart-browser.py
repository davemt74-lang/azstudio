#!/usr/bin/env python3
"""Real cart preview, guest/account isolation and responsive header acceptance."""
import importlib.util
from pathlib import Path
from urllib.parse import urlparse
from playwright.sync_api import expect

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('store', ROOT / 'tests/shop-store-browser.py')
store = importlib.util.module_from_spec(spec); spec.loader.exec_module(store)


def open_cart(page):
    page.locator('#azh-header-cart > summary').click()
    expect(page.locator('[data-cart-status]')).not_to_have_text('Loading your cart…')
    expect(page.locator('[data-cart-retry]')).to_be_hidden()
    return page.locator('#azh-header-cart-panel')


def responsive(page, signed_in):
    for width, height in [(1440, 900), (768, 900), (430, 932), (414, 896), (390, 844), (320, 568), (667, 375)]:
        page.set_viewport_size({'width': width, 'height': height})
        if page.locator('#azh-header-cart').get_attribute('open') is None:
            open_cart(page)
        panel = page.locator('#azh-header-cart-panel')
        expect(panel.get_by_role('link', name='View cart', exact=True)).to_be_visible()
        box = panel.bounding_box(); icon = page.locator('#azh-header-cart > summary').bounding_box()
        assert box and box['x'] >= 0 and box['x'] + box['width'] <= width + 1, ('Dropdown outside viewport', width, box)
        assert box['y'] + box['height'] <= height, ('Dropdown footer outside viewport', width, height, box)
        assert icon and icon['x'] + icon['width'] >= width - 40, ('Cart not right aligned', width, icon)
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 2'), ('Header overflow', width)
        assert panel.evaluate('(el) => el.scrollHeight <= el.clientHeight + 1'), 'Dropdown must not have an inner scrollbar'
        page.screenshot(path=str(store.OUT / f'header-cart-{signed_in}-{width}.png'))
    page.set_viewport_size({'width': 390, 'height': 844})


def journey(browser, base, app, hoodie):
    store.sql(app, 'UPDATE commerce_product_fulfillment SET on_hand=100,revision=revision+1')
    second = store.sql(app, "SELECT id FROM commerce_products WHERE title='Catalog item 00'")[0]['id']
    third = store.sql(app, "SELECT id FROM commerce_products WHERE title='Catalog item 01'")[0]['id']
    guest = browser.new_context(viewport={'width': 390, 'height': 844})
    page = guest.new_page(); errors = []; page.on('pageerror', lambda error: errors.append(str(error)))
    initial = store.sql(app, 'SELECT COUNT(*) AS n FROM shop_carts')[0]['n']
    response = guest.request.get(base + 'shop-cart-summary.php')
    assert response.status == 200 and response.json()['cart']['quantity'] == 0
    assert 'no-store' in response.headers.get('cache-control', '')
    assert store.sql(app, 'SELECT COUNT(*) AS n FROM shop_carts')[0]['n'] == initial
    assert not any(c['name'] == 'azh_cart' for c in guest.cookies())
    assert guest.request.post(base + 'shop-cart-summary.php').status == 405
    page.goto(base + 'shop.php')
    expect(page.locator('#azh-global-navigation').get_by_role('link', name='Cart', exact=True)).to_have_count(0)
    panel = open_cart(page); expect(panel).to_contain_text('Your cart is empty')
    expect(panel.locator('[data-cart-checkout]')).to_be_hidden()
    page.keyboard.press('Escape')
    expect(page.locator('#azh-header-cart > summary')).to_be_focused()
    expect(panel).to_be_hidden()
    page.get_by_role('button', name='Open navigation', exact=True).click()
    # The navigation is a modal drawer: background header controls are inert
    # until it closes. Escape restores its trigger, then the cart can open.
    expect(page.locator('#azh-global-navigation')).to_be_visible()
    page.keyboard.press('Escape')
    expect(page.locator('#azh-global-navigation')).to_be_hidden()
    open_cart(page)
    page.locator('[data-cart-close]').click()
    # A failed fetch keeps View cart and a usable retry in the dropdown.
    page.route('**/shop-cart-summary.php', lambda route: route.fulfill(status=503, content_type='application/json', body='{"ok":false}'), times=1)
    page.locator('#azh-header-cart > summary').click()
    expect(page.locator('[data-cart-retry]')).to_be_visible()
    expect(panel.get_by_role('link', name='View cart', exact=True)).to_be_visible()
    page.get_by_role('button', name='Try again', exact=True).click()
    expect(panel).to_contain_text('Your cart is empty')
    page.keyboard.press('Escape')
    for product in [hoodie, second, third]:
        page.goto(base + 'shop-product.php?id=' + product)
        page.get_by_role('button', name='Add to cart', exact=True).click()
    expect(page.locator('[data-cart-badge]')).to_have_text('3')
    expected = sum(row['price_cents'] for row in store.sql(app, 'SELECT price_cents FROM commerce_products WHERE id IN (?,?,?)', (hoodie, second, third)))
    panel = open_cart(page)
    expect(panel.locator('.azh-cart-menu__item')).to_have_count(3)
    expect(panel.locator('[data-cart-total]')).to_have_text(f'${expected / 100:,.2f} USD')
    expect(panel.locator('[data-cart-checkout]')).to_have_attribute('href', urlparse(base).path + 'login.php?return=cart.php')
    responsive(page, False)
    page.locator('#azh-global-header').click(position={'x': 2, 'y': 2})
    expect(panel).to_be_hidden()
    open_cart(page); panel.get_by_role('link', name='View cart', exact=True).click()
    expect(page).to_have_url(base + 'cart.php')
    page.locator('[data-cart-item]').first.locator('[name=quantity]').fill('2')
    page.locator('[data-cart-item]').first.get_by_role('button', name='Update', exact=True).click()
    expect(page.locator('[data-cart-badge]')).to_have_text('4')
    # Real login merges the same saved cart; checkout still requires an account.
    open_cart(page).get_by_role('link', name='Sign in to checkout', exact=True).click()
    page.locator('[name=email]').fill('store-102@example.invalid')
    page.locator('[name=password]').fill('fixture-only-password')
    page.get_by_role('button', name='Sign in', exact=True).click()
    expect(page).to_have_url(base + 'cart.php')
    panel = open_cart(page); expect(panel.locator('[data-cart-status]')).to_have_text('4 items in your cart')
    expect(panel.locator('[data-cart-checkout]')).to_have_attribute('href', urlparse(base).path + 'cart.php#cart-checkout')
    responsive(page, True)
    page.keyboard.press('Escape')
    page.locator('#azh-account-menu > summary').click()
    open_cart(page); expect(page.locator('#azh-account-menu')).not_to_have_attribute('open', '')
    page.locator('#azh-global-header').click(position={'x': 2, 'y': 2}); expect(panel).to_be_hidden()
    owned = store.sql(app, 'SELECT id FROM shop_carts WHERE user_id=102')[0]['id']
    for identity in [100, 101, 103]:
        other = store.actor(browser, base, identity)
        assert other.request.get(base + 'shop-cart-summary.php?cartId=' + owned + '&userId=102').json()['cart']['items'] == []
        other_page = other.new_page(); other_page.goto(base + 'shop.php')
        expect(open_cart(other_page)).to_contain_text('Your cart is empty')
        other.close()
    # Native details and the complete cart still work with JavaScript disabled.
    plain = browser.new_context(java_script_enabled=False, viewport={'width': 320, 'height': 568})
    plain_page = plain.new_page(); plain_page.goto(base + 'shop.php')
    plain_page.locator('#azh-header-cart > summary').click()
    plain_page.locator('#azh-header-cart-panel').get_by_role('link', name='View cart', exact=True).click()
    expect(plain_page).to_have_url(base + 'cart.php')
    plain.close()
    assert not errors, errors
    guest.close()
    print('Header cart: real guest/account merge, retry, keyboard, right alignment and no overflow PASS', base, flush=True)


def check(browser, base, app, ids):
    journey(browser, base, app, ids['hoodie'])
    journey(browser, base + 'studio/', app / 'studio', ids['hoodie'])


store.check = check
if __name__ == '__main__': store.run()
