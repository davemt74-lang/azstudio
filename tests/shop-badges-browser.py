#!/usr/bin/env python3
"""Admin badge forms, real sale lifecycle and responsive public badge rendering.

Uses the isolated shop fixture. No real payment or provider is called.
Run in the hosted browser CI environment, not the managed Sites preview.
"""
import importlib.util
from pathlib import Path
from playwright.sync_api import expect

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('store_badges', ROOT / 'tests/shop-store-browser.py')
store = importlib.util.module_from_spec(spec); spec.loader.exec_module(store)


def check(browser, base, app, ids):
    ac = store.actor(browser, base, 100); admin = ac.new_page()
    guest = browser.new_context(viewport={'width': 1440, 'height': 1000}); page = guest.new_page()
    errors = []
    for p in [admin, page]: p.on('pageerror', lambda error: errors.append(str(error)))
    product = ids['hoodie']; edit = 'shop-admin.php?edit=' + product
    admin.goto(base + edit); form = admin.locator('#shop-product-editor')
    editor = form.locator('[data-badge-editor]')
    expect(editor.locator('[data-badge-row]:visible')).to_have_count(0)
    for number, label, shape, color in [(1, 'best-seller', 'circle', 'gold'), (2, 'exclusive', 'square', 'ink'), (3, 'custom', 'banner', 'white')]:
        editor.get_by_role('button', name='Add badge', exact=True).click()
        editor.get_by_label(f'Badge {number} label', exact=True).select_option(label)
        editor.get_by_label(f'Badge {number} shape', exact=True).select_option(shape)
        editor.get_by_label(f'Badge {number} color', exact=True).select_option(color)
        if label == 'custom': editor.get_by_label('Badge 3 custom text', exact=True).fill('<b>Studio favorite</b>')
    expect(editor.get_by_role('button', name='Add badge', exact=True)).to_be_disabled()
    editor.get_by_label('Badge corner', exact=True).select_option('bottom-right')
    editor.get_by_label('Badge size', exact=True).select_option('large')
    expect(editor.locator('[data-badge-preview] [data-product-badge]')).to_have_count(4)
    form.get_by_role('button', name='Save product', exact=True).click()
    expect(admin.locator('.azh-store-success')).to_have_text('Catalog updated.')
    expect(admin.get_by_label('Badge 3 custom text', exact=True)).to_have_value('<b>Studio favorite</b>')
    assert len(store.sql(app, 'SELECT * FROM shop_product_badges WHERE product_id=?', (product,))) == 1
    page.goto(base + 'shop-product.php?id=' + product)
    badges = page.locator('.azh-shop-gallery-main [data-product-badges]')
    expect(badges).to_have_attribute('data-position', 'bottom-right')
    expect(badges.locator('[data-product-badge]')).to_have_count(3)
    expect(badges.locator('[data-product-badge=custom]')).to_have_text('<b>Studio favorite</b>')
    expect(badges.locator('b')).to_have_count(0)
    for shape in ['circle', 'square', 'banner']: expect(badges.locator('.azh-product-badge--' + shape)).to_have_count(1)
    page.goto(base + 'shop.php?q=AZHottie+Crop+Hoodie#shop-browse')
    expect(page.locator('[data-shop-product] [data-product-badge=best-seller]')).to_have_count(1)
    # A real promotion supplies the badge. No typed savings or coupon is used.
    admin.goto(base + 'shop-promotions.php'); promotion = admin.locator('#shop-promotion-editor')
    promotion.get_by_label('Promotion title', exact=True).fill('Badge sale acceptance')
    promotion.get_by_label('Offer description', exact=True).fill('Active sale for badge acceptance')
    promotion.get_by_label('Discount value (percent or USD)', exact=True).fill('20')
    promotion.get_by_label('Applies to', exact=True).select_option('store')
    promotion.get_by_label('State', exact=True).select_option('published')
    promotion.get_by_role('button', name='Save promotion', exact=True).click()
    expect(admin.locator('.azh-store-success')).to_be_visible()
    sale = store.sql(app, "SELECT id FROM shop_sale_campaigns WHERE title='Badge sale acceptance'")[0]['id']
    page.goto(base + 'shop-product.php?id=' + product)
    # $49.99 becomes $40.00: 19.98% actual saving rounds down to 19%.
    expect(page.locator('.azh-shop-gallery-main [data-product-badge=automatic-sale]')).to_have_text('Save 19%')
    # Real SSR fragments retain the badge on the Load more boundary.
    page.goto(base + 'shop.php?category=fitness&q=Catalog+item')
    expect(page.locator('[data-shop-product]')).to_have_count(24)
    page.get_by_role('link', name='Load more', exact=True).click()
    expect(page.locator('[data-shop-product]')).to_have_count(48)
    expect(page.locator('[data-shop-product] [data-product-badge=automatic-sale]')).to_have_count(48)
    for width in [1440, 768, 390, 320]:
        for p, target in [(admin, edit), (page, 'shop-product.php?id=' + product), (page, 'shop-category.php?category=apparel')]:
            p.set_viewport_size({'width': width, 'height': 1000}); p.goto(base + target)
            assert p.evaluate('document.documentElement.scrollWidth <= innerWidth + 2'), (target, width)
            assert p.locator('[data-product-badge]').evaluate_all('''nodes => nodes.every(node => {
                const r=node.getBoundingClientRect(), parent=node.parentElement.parentElement.getBoundingClientRect();
                return r.width>0 && r.left>=parent.left-1 && r.right<=parent.right+1 && r.top>=parent.top-1 && r.bottom<=parent.bottom+1;
            })'''), ('Badge outside photo', target, width)
    admin.goto(base + edit); admin.get_by_label('Automatic sale badge', exact=True).select_option('sale')
    admin.get_by_role('button', name='Save product', exact=True).click(); expect(admin.locator('.azh-store-success')).to_be_visible()
    page.goto(base + 'shop-product.php?id=' + product)
    expect(page.locator('.azh-shop-gallery-main [data-product-badge=automatic-sale]')).to_have_text('On Sale')
    admin.goto(base + 'shop-promotions.php?edit=' + sale)
    admin.get_by_label('State', exact=True).select_option('paused')
    admin.get_by_role('button', name='Save promotion', exact=True).click(); expect(admin.locator('.azh-store-success')).to_be_visible()
    page.reload(); expect(page.locator('[data-product-badge=automatic-sale]')).to_have_count(0)
    expect(page.locator('.azh-shop-gallery-main [data-product-badge]')).to_have_count(3)
    # Remove is persisted; a stale edit is rejected without erasing newer badges.
    admin.goto(base + edit); stale = ac.new_page(); stale.goto(base + edit)
    admin.get_by_role('button', name='Remove badge 2', exact=True).click()
    admin.get_by_role('button', name='Save product', exact=True).click(); expect(admin.locator('.azh-store-success')).to_be_visible()
    stale.get_by_role('button', name='Save product', exact=True).click(); expect(stale.locator('.azh-store-error')).to_be_visible()
    page.reload(); expect(page.locator('.azh-shop-gallery-main [data-product-badge]')).to_have_count(2)
    assert ac.request.post(base + edit, form={'action':'product','badges[position]':'top-left'}).status == 403
    admin.goto(base + edit)
    posted = admin.locator('#shop-product-editor').evaluate('''form => Object.fromEntries(Array.from(new FormData(form).entries()))''')
    posted['badges[items][0][type]'] = 'invalid-label'
    response = ac.request.post(base + edit, form=posted)
    assert response.status == 400 and 'Badge label' in response.text() and 'Fatal error' not in response.text()
    page.reload(); expect(page.locator('.azh-shop-gallery-main [data-product-badge]')).to_have_count(2)
    for identity in [101, 102, 103]:
        member = store.actor(browser, base, identity)
        assert member.request.get(base + edit).status == 403
        member.close()
    assert not errors, errors
    print('Badge editor add/remove/save/preview, escaped text, sale lifecycle, Load more, roles and responsive photo bounds: PASS', flush=True)
    guest.close(); ac.close()


store.check = check
if __name__ == '__main__': store.run()
