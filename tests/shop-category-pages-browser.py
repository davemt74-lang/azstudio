#!/usr/bin/env python3
"""Dedicated category navigation and real administrator header image uploads."""
import importlib.util
import re
from pathlib import Path
from playwright.sync_api import expect

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('store', ROOT / 'tests/shop-store-browser.py')
store = importlib.util.module_from_spec(spec); spec.loader.exec_module(store)


def journey(browser, base, app):
    guest = browser.new_context(viewport={'width': 1440, 'height': 900})
    page = guest.new_page(); errors = []; page.on('pageerror', lambda e: errors.append(str(e)))
    page.goto(base + 'shop.php')
    navigation = page.locator('.azh-shop-filters')
    for label in ['Clothing', 'Fitness', 'Swim & Beachwear', 'Accessories', 'Bedroom', 'Gifts']:
        expect(navigation.get_by_role('link', name=label, exact=True)).to_be_visible()
    navigation.get_by_role('link', name='Swim & Beachwear', exact=True).click()
    expect(page).to_have_url(re.compile(re.escape(base) + r'shop-category.php\?category=swim-beachwear(?:&|$)'))
    expect(page.locator('[data-shop-product]')).to_have_count(0)
    navigation.get_by_role('link', name='Bedroom', exact=True).click()
    expect(page).to_have_url(re.compile(re.escape(base) + r'shop-category.php\?category=lifestyle(?:&|$)'))
    assert set(page.locator('[data-shop-product]').evaluate_all('(nodes)=>nodes.map(n=>n.dataset.category)')) == {'lifestyle'}
    navigation.get_by_role('link', name='All products', exact=True).click()
    page.locator('[data-category-card="apparel"]').click()
    expect(page).to_have_url(base + 'shop-category.php?category=apparel')
    expect(page.get_by_role('heading', name='Clothing', exact=True)).to_be_visible()
    expect(page.locator('[data-section=hero],[data-section=featured]')).to_have_count(0)
    expect(page.get_by_role('heading', name='Explore the Collection', exact=True)).to_have_count(0)
    expect(page.locator('.azh-shop-tool-row')).to_have_count(0)
    assert set(page.locator('[data-shop-product]').evaluate_all('(nodes)=>nodes.map(n=>n.dataset.category)')) == {'apparel'}
    page.locator('.azh-shop-category-photo img').evaluate('(image)=>image.decode()')
    page.get_by_role('link', name='View photos & details', exact=True).first.click()
    page.locator('.azh-shop-card-kicker').get_by_role('link', name='Clothing', exact=True).click()
    expect(page).to_have_url(base + 'shop-category.php?category=apparel')
    page.locator('.azh-shop-filters').get_by_role('link', name='Fitness', exact=True).click()
    expect(page).to_have_url(re.compile(re.escape(base) + r'shop-category.php\?category=fitness'))
    # Existing bookmarked query/sort filters remain valid without a search row.
    page.goto(base + 'shop-category.php?category=fitness&q=Catalog+item&sort=price-high')
    expect(page.locator('#azh-shop-count')).to_have_text('55 products')
    page.route('**/shop-category.php?**page=2**', lambda route: route.abort(), times=1)
    page.get_by_role('link', name='Load more', exact=True).click()
    expect(page.locator('[data-store-load-status]')).not_to_be_empty()
    expect(page.locator('[data-shop-product]')).to_have_count(24)
    page.get_by_role('link', name='Load more', exact=True).click()
    expect(page.locator('[data-shop-product]')).to_have_count(48)
    page.get_by_role('link', name='Load more', exact=True).click()
    expect(page.locator('[data-shop-product]')).to_have_count(55)
    prices = page.locator('[data-shop-product]').evaluate_all('(nodes)=>nodes.map(n=>Number(n.dataset.price))')
    assert prices == sorted(prices, reverse=True)
    assert len(set(page.locator('[data-store-item]').evaluate_all('(nodes)=>nodes.map(n=>n.dataset.storeItem)'))) == 55
    assert guest.request.get(base + 'shop-category.php?category=missing').status == 404
    assert guest.request.get(base + 'shop-category.php?category[]=apparel').status == 404
    admin_context = store.actor(browser, base, 100); admin = admin_context.new_page()
    admin.on('pageerror', lambda e: errors.append(str(e)))
    admin.goto(base + 'shop-categories.php')
    section = admin.locator('[data-category-editor="apparel"]')
    form = section.locator('form[enctype="multipart/form-data"]')
    before = store.sql(app, "SELECT revision FROM shop_categories WHERE slug='apparel'")[0]['revision']
    form.get_by_label('Category description', exact=True).fill('Everyday comfort <script>window.categoryInjected=true</script>')
    form.get_by_label('Image description', exact=True).fill('Studio collection header')
    form.get_by_label('Category header image', exact=True).set_input_files(str(ROOT / 'assets/shop-editorial-hero-v157.webp'))
    form.get_by_role('button', name='Upload category header image', exact=True).click()
    expect(admin.locator('.azh-store-success')).to_be_visible()
    first = store.sql(app, "SELECT * FROM shop_category_headers WHERE category_slug='apparel'")[0]
    image = base + 'shop-category-media.php?id=' + first['image_id']
    assert guest.request.get(image).status == 200
    assert 'no-store' in guest.request.get(image).headers.get('cache-control', '')
    assert admin_context.request.post(base + 'shop-categories.php', form={'action': 'removeHeader', 'slug': 'apparel', 'revision': str(before)}).status == 403
    csrf = form.locator('[name=csrf]').input_value()
    assert admin_context.request.post(base + 'shop-categories.php', form={'csrf': csrf, 'action': 'removeHeader', 'slug': 'apparel', 'revision': str(before)}).status == 409
    assert guest.request.get(image).status == 200
    page.goto(base + 'shop-category.php?category=apparel')
    expect(page.locator('.azh-shop-category-copy,.azh-shop-category-description')).to_have_count(0)
    assert page.evaluate('window.categoryInjected === undefined')
    expect(page.locator('.azh-shop-category-photo img')).to_have_attribute('alt', 'Studio collection header')
    page.locator('.azh-shop-category-photo img').evaluate('(image)=>image.decode()')
    # A browser-supplied executable image cannot replace the saved banner.
    form.get_by_label('Category header image', exact=True).set_input_files({'name': 'header.svg', 'mimeType': 'image/svg+xml', 'buffer': ('<svg xmlns="http://www.w3.org/2000/svg"><script>bad()</script><!--' + 'x' * 500 + '--></svg>').encode()})
    form.get_by_role('button', name='Upload category header image', exact=True).click()
    expect(admin.locator('.azh-store-error')).to_contain_text('image', ignore_case=True)
    assert store.sql(app, "SELECT image_id FROM shop_category_headers WHERE category_slug='apparel'")[0]['image_id'] == first['image_id']
    form.get_by_label('Category description', exact=True).fill('Everyday comfort, curated for you.')
    form.get_by_label('Category header image', exact=True).set_input_files(str(ROOT / 'assets/shop-demo-bottle-v157.webp'))
    form.get_by_role('button', name='Upload category header image', exact=True).click()
    expect(admin.locator('.azh-store-success')).to_be_visible()
    current = store.sql(app, "SELECT * FROM shop_category_headers WHERE category_slug='apparel'")[0]
    current_image = base + 'shop-category-media.php?id=' + current['image_id']
    assert current['image_id'] != first['image_id'] and guest.request.get(image).status == 404
    fan = store.actor(browser, base, 103)
    assert fan.request.post(base + 'shop-categories.php', form={'action': 'removeHeader', 'slug': 'apparel'}).status == 403
    section.get_by_label('Visible in shop', exact=True).uncheck()
    section.get_by_role('button', name='Save category', exact=True).click()
    assert guest.request.get(base + 'shop-category.php?category=apparel').status == 404
    assert guest.request.get(current_image).status == 404 and fan.request.get(current_image).status == 404
    assert admin_context.request.get(current_image).status == 200
    section.get_by_label('Visible in shop', exact=True).check()
    section.get_by_role('button', name='Save category', exact=True).click()
    for width in [1440, 768, 430, 390, 320]:
        page.set_viewport_size({'width': width, 'height': 900})
        page.goto(base + 'shop-category.php?category=apparel')
        expect(page.get_by_role('heading', name='Clothing', exact=True)).to_be_visible()
        banner = page.locator('.azh-shop-category-photo').bounding_box()
        assert banner and abs(banner['x']) <= 1 and banner['width'] >= width - 20, ('Header image must be full width', width, banner)
        expect(page.locator('.azh-shop-tool-row,#azh-catalog-title')).to_have_count(0)
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 2'), ('Category overflow', width)
        page.screenshot(path=str(store.OUT / f'category-{width}.png'))
        admin.set_viewport_size({'width': width, 'height': 900})
        assert admin.evaluate('document.documentElement.scrollWidth <= innerWidth + 2'), ('Category admin overflow', width)
    form.get_by_role('button', name='Remove header image', exact=True).click()
    expect(admin.locator('.azh-store-success')).to_be_visible()
    assert guest.request.get(current_image).status == 404
    assert not (app / 'storage/category-images' / current['storage_name']).exists()
    page.reload(); page.locator('.azh-shop-category-photo img').evaluate('(image)=>image.decode()')
    assert 'shop-category-media.php' not in page.locator('.azh-shop-category-photo img').get_attribute('src')
    expect(form.get_by_label('Category description', exact=True)).to_have_value('Everyday comfort, curated for you.')
    new = admin.locator('[data-category-editor=""]')
    new.get_by_label('Category name', exact=True).fill('Wellness')
    new.get_by_label('URL name', exact=True).fill('wellness')
    new.get_by_role('button', name='Save category', exact=True).click()
    wellness = admin.locator('[data-category-editor="wellness"]')
    wellness.get_by_label('Category description', exact=True).fill('New favorites are coming.')
    wellness.get_by_role('button', name='Save header text', exact=True).click()
    page.goto(base + 'shop-category.php?category=wellness')
    expect(page.get_by_role('heading', name='Wellness', exact=True)).to_be_visible()
    expect(page.locator('[data-shop-product]')).to_have_count(0)
    expect(page.locator('.azh-shop-category-copy,.azh-shop-category-description')).to_have_count(0)
    assert not errors, errors
    for context in [guest, admin_context, fan]: context.close()
    print('Category pages: navigation, filtered Load more, real upload/replace/remove, permissions and responsive layouts PASS', base, flush=True)


def check(browser, base, app, ids):
    journey(browser, base, app)
    journey(browser, base + 'studio/', app / 'studio')


store.check = check
if __name__ == '__main__': store.run()
