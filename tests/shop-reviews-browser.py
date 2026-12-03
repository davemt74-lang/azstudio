#!/usr/bin/env python3
"""Verified review publishing and privacy; payment proofs are isolated fixtures."""
import importlib.util,subprocess
from pathlib import Path
from playwright.sync_api import expect
ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('review_store',ROOT/'tests/shop-store-browser.py')
store=importlib.util.module_from_spec(spec);spec.loader.exec_module(store)

def journey(browser,base,app,product):
    subprocess.run(['php',str(ROOT/'tests/fixtures/shop-reviews.php'),str(app)],check=True,capture_output=True,text=True)
    buyer=store.actor(browser,base,102);staff=store.actor(browser,base,100);model=store.actor(browser,base,101);guest=browser.new_context()
    page=buyer.new_page();admin=staff.new_page();public=guest.new_page();path='shop-reviews.php?product='+product
    public.goto(base+path);expect(public.locator('.azh-review-summary')).to_contain_text('5.0 / 5');expect(public.get_by_role('link',name='Sign in to review',exact=True)).to_be_visible()
    page.goto(base+path);page.locator('select[name=rating]').select_option('1');page.get_by_label('Review title (optional)',exact=True).fill('Honest fit feedback');page.get_by_label('Your review',exact=True).fill('<b>Not the right fit for me.</b>')
    page.get_by_role('button',name='Submit review for publication',exact=True).click();expect(page.locator('.azh-store-success')).to_be_visible();expect(page.locator('#write-review')).to_contain_text('pending')
    public.reload();expect(public.locator('.azh-review-card')).to_have_count(1)
    admin.goto(base+'shop-review-admin.php');expect(admin.locator('.azh-review-card')).to_have_count(1)
    assert model.request.get(base+'shop-review-admin.php').status==403
    assert buyer.request.post(base+path,form={'action':'save','productId':product,'rating':5,'body':'Forged'}).status==403
    admin.get_by_role('button',name='Publish review',exact=True).click();expect(admin.locator('.azh-store-success')).to_be_visible()
    public.reload();expect(public.locator('.azh-review-summary')).to_contain_text('3.0 / 5');expect(public.locator('.azh-review-card')).to_have_count(2)
    expect(public.locator('.azh-review-card b')).to_have_count(0);expect(public.locator('.azh-review-list')).to_contain_text('<b>Not the right fit for me.</b>')
    assert 'store-102@example.invalid' not in public.content()
    page.goto(base+path);page.locator('select[name=rating]').select_option('2');page.get_by_label('Your review',exact=True).fill('Updated review after trying the product again.');page.get_by_role('button',name='Submit review for publication',exact=True).click();expect(page.locator('#write-review')).to_contain_text('pending')
    public.reload();expect(public.locator('.azh-review-summary')).to_contain_text('5.0 / 5')
    page.get_by_role('button',name='Withdraw my review',exact=True).click();expect(page.locator('#write-review')).to_contain_text('withdrawn')
    page.goto(base+'my-reviews.php');expect(page.locator('[data-store-item]')).to_have_count(1);expect(page.locator('[data-store-item]')).to_contain_text('withdrawn')
    for width in [1440,768,414,320]:
        for p,target in [(page,path),(public,'shop-product.php?id='+product+'#product-reviews'),(admin,'shop-review-admin.php?state=withdrawn')]:
            p.set_viewport_size({'width':width,'height':900});p.goto(base+target)
            assert p.evaluate('document.documentElement.scrollWidth <= innerWidth+2'),(target,width)
    for context in [buyer,staff,model,guest]:context.close()
    print('Verified review editor, moderation, rating totals, privacy, edits/withdrawal and responsive layouts PASS',base,flush=True)

def check(browser,base,app,ids):
    journey(browser,base,app,ids['hoodie']);journey(browser,base+'studio/',app/'studio',ids['hoodie'])
store.check=check
if __name__=='__main__':store.run()
