#!/usr/bin/env python3
"""Shared footer and policy pages through real protected admin forms."""
import importlib.util
from pathlib import Path
from urllib.parse import urlparse
from playwright.sync_api import expect

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('store', ROOT / 'tests/shop-store-browser.py')
store = importlib.util.module_from_spec(spec); spec.loader.exec_module(store)


def journey(browser, base, app, ids):
    guest = browser.new_context(viewport={'width': 1440, 'height': 1000})
    page = guest.new_page(); errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    for route in ['shop.php', 'about.php', 'watch.php', 'live-shows.php', 'apply.php', 'login.php', 'signup.php', 'cart.php', 'privacy.php', 'terms.php', 'shop-category.php?category=apparel', 'shop-product.php?id='+ids['hoodie']]:
        page.goto(base+route)
        footer = page.locator('#azh-global-footer')
        expect(footer).to_have_count(1)
        expect(footer.get_by_role('link', name='Privacy Policy', exact=True)).to_have_attribute('href', urlparse(base).path+'privacy.php')
        expect(footer.get_by_role('link', name='Create an account', exact=True)).to_have_count(1)
        expect(footer.get_by_role('link', name='Account settings', exact=True)).to_have_count(0)
        expect(footer.locator('.azh-footer-socials')).to_have_count(0)
    assert guest.request.get(base+'site-settings.php').url.endswith('login.php')

    # The public index places all three destinations beneath the hero image.
    page.goto(base+'index.php')
    header_links = page.locator('#azh-global-navigation a:visible').all_text_contents()
    assert header_links == ['Watch Episode', 'Live', 'Model Casting', 'Sign In'], header_links
    expect(page.locator('#azh-global-header').get_by_role('link', name='Join AZHottie', exact=True)).to_have_count(0)
    expect(page.locator('#azh-global-header').get_by_text('More', exact=True)).to_have_count(0)
    features = page.locator('#azh-header-features')
    expect(features.locator('a')).to_have_count(3)
    hero = page.locator('[data-section="hero"]').bounding_box()
    assert abs(features.bounding_box()['y']-(hero['y']+hero['height'])) < 2
    assert features.get_by_role('link', name='Watch Live', exact=True).get_attribute('href').endswith('login.php?return=live.php')
    cards = page.locator('[data-category-card]').evaluate_all('(nodes)=>nodes.map(n=>Math.round(n.getBoundingClientRect().top))')
    assert len(set(cards)) == 1, cards
    for width in [320, 414]:
        page.set_viewport_size({'width': width, 'height': 900})
        page.goto(base+'index.php')
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
        row = page.locator('.azh-shop-filters a').evaluate_all('(nodes)=>nodes.map(n=>Math.round(n.getBoundingClientRect().top))')
        assert len(set(row)) == 1
        top = page.locator('#azh-shop').bounding_box()['y']
        toggle = page.get_by_role('button', name='Open navigation', exact=True)
        toggle.click()
        panel = page.locator('#azh-global-navigation')
        expect(panel).to_have_attribute('aria-modal', 'true')
        assert panel.evaluate('(e)=>getComputedStyle(e).position') == 'fixed'
        assert page.locator('#azh-shop').bounding_box()['y'] == top
        page.keyboard.press('Shift+Tab')
        assert panel.evaluate('(e)=>e.contains(document.activeElement)')
        page.keyboard.press('Escape')
        expect(toggle).to_be_focused()
        expect(toggle).to_have_attribute('aria-expanded', 'false')
        toggle.click(); page.mouse.click(page.evaluate('document.documentElement.clientWidth')-6, 350)
        expect(toggle).to_have_attribute('aria-expanded', 'false')
    page.set_viewport_size({'width': 1440, 'height': 1000})

    admin_context = store.actor(browser, base, 100); admin = admin_context.new_page()
    stale = admin_context.new_page()
    admin.goto(base+'site-settings.php'); stale.goto(base+'site-settings.php')
    form = admin.locator('form').filter(has=admin.get_by_role('button', name='Save site settings', exact=True))
    token = form.locator('[name=csrf]').input_value()
    revision = form.locator('[name=revision]').input_value()
    before = admin_context.request.post(base+'site-settings.php', form={'revision': revision, 'about': 'CSRF overwrite'})
    assert before.status == 403 and not (app/'storage/site-footer.php').exists()
    admin.get_by_label('Public email', exact=True).fill('footer-test@example.invalid')
    admin.get_by_label('Instagram profile URL', exact=True).fill('https://www.instagram.com/azhottie_fixture/')
    admin.get_by_label('YouTube profile URL', exact=True).fill('https://www.youtube.com/@azhottie_fixture')
    admin.get_by_label('Short about text', exact=True).fill('AZHottie creators, style and stories. <script>window.footerInjected=true</script>')
    admin.get_by_role('button', name='Save site settings', exact=True).click()
    expect(admin.locator('.azh-store-success')).to_be_visible()
    # The lower policy links remain clickable above the fixed member composer.
    admin.locator('#azh-global-footer').get_by_role('link', name='Privacy Policy', exact=True).click()
    expect(admin.get_by_role('heading', name='Privacy Policy', exact=True)).to_be_visible()
    expect(admin.locator('#contact a')).to_have_attribute('href', 'mailto:footer-test@example.invalid')
    assert 'We do not sell your personal information.' in admin.locator('main').inner_text()
    stale.get_by_label('Short about text', exact=True).fill('Stale overwrite')
    stale.get_by_role('button', name='Save site settings', exact=True).click()
    expect(stale.locator('.azh-store-error')).to_contain_text('changed in another window')
    page.goto(base+'shop.php')
    footer = page.locator('#azh-global-footer')
    expect(footer.locator('.azh-footer-socials a')).to_have_count(2)
    expect(footer.locator('.azh-footer-email')).to_have_text('footer-test@example.invalid')
    assert page.evaluate('window.footerInjected === undefined')
    columns = footer.locator('.azh-footer-columns > *').evaluate_all('(nodes)=>nodes.map(n=>Math.round(n.getBoundingClientRect().top))')
    assert len(set(columns)) == 1, columns
    for width in [320, 375, 414, 768]:
        page.set_viewport_size({'width': width, 'height': 900})
        footer.get_by_role('link', name='Privacy Policy', exact=True).scroll_into_view_if_needed()
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), width
    footer.get_by_role('link', name='Terms of Service', exact=True).click()
    expect(page.get_by_role('heading', name='Terms of Service', exact=True)).to_be_visible()

    for identity in [100, 101, 102, 103]:
        context = store.actor(browser, base, identity); member = context.new_page()
        member.goto(base+'feed.php')
        expect(member.locator('#azh-global-footer')).to_have_count(1)
        footer = member.locator('#azh-global-footer')
        expect(footer.get_by_role('link', name='Account settings', exact=True)).to_have_count(1)
        expect(footer.get_by_role('link', name='Create an account', exact=True)).to_have_count(0)
        assert not footer.locator('a[href$="admin.php"],a[href$="site-settings.php"]').count()
        footer.get_by_role('link', name='Terms of Service', exact=True).click()
        expect(member.get_by_role('heading', name='Terms of Service', exact=True)).to_be_visible()
        if identity != 100:
            assert context.request.get(base+'site-settings.php').status == 403
            assert context.request.post(base+'site-settings.php', form={'csrf': token, 'revision': '1', 'about': 'Unauthorized'}).status == 403
        context.close()
    # Hidden categories disappear from the footer as well as the main menu.
    store.sql(app, "UPDATE shop_categories SET active=0 WHERE slug='fitness'")
    page.goto(base+'shop.php')
    expect(page.locator('#azh-global-footer').get_by_role('link', name='Fitness', exact=True)).to_have_count(0)
    # Restore catalog visibility for the shared runner's independent nested smoke check.
    store.sql(app, "UPDATE shop_categories SET active=1 WHERE slug='fitness'")
    assert not errors, errors
    guest.close(); admin_context.close()
    print('Universal footer, public policies, admin settings/CSRF/revisions, roles and mobile widths: PASS', base, flush=True)


def check(browser, base, app, ids):
    journey(browser, base, app, ids)
    # The nested copy has independent catalog IDs and footer settings.
    nested_ids = dict(ids)
    nested_ids['hoodie'] = store.sql(app/'studio', "SELECT id FROM commerce_products WHERE title='AZHottie Crop Hoodie'")[0]['id']
    journey(browser, base+'studio/', app/'studio', nested_ids)


store.check = check
if __name__ == '__main__': store.run()
