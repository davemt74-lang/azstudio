#!/usr/bin/env python3
"""Private gift journey with a simulated provider; hosted CI owns its browser."""
import importlib.util,json,hashlib,hmac,subprocess,time
from pathlib import Path
from playwright.sync_api import expect
ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('gift_store',ROOT/'tests/shop-store-browser.py')
store=importlib.util.module_from_spec(spec);spec.loader.exec_module(store)

def journey(browser,base,app,product):
    subprocess.run(['php',str(ROOT/'tests/fixtures/shop-gifts.php'),str(app)],check=True)
    model=store.actor(browser,base,101);buyer=store.actor(browser,base,102);other=store.actor(browser,base,103)
    creator=model.new_page();page=buyer.new_page();creator.goto(base+'gift-settings.php')
    for label,value in [('Delivery name','PRIVATE FIXTURE NAME'),('Street address','123 PRIVATE FIXTURE STREET'),('City','Phoenix'),('State (two letters)','AZ'),('ZIP code','85001'),('Delivery phone','6025550100')]:creator.get_by_label(label,exact=True).fill(value)
    creator.get_by_label('Accept gifts from my model wishlist',exact=True).check();creator.get_by_role('button',name='Save gift delivery',exact=True).click()
    expect(creator.locator('.azh-store-success')).to_be_visible()
    creator.goto(base+'shop-product.php?id='+product);creator.get_by_role('button',name='Add to model wishlist',exact=True).click();expect(creator.locator('[data-wishlist-status]')).to_contain_text('Saved.')
    page.goto(base+'model-wishlist.php?user=101');page.get_by_role('link',name='Buy a gift (test)',exact=True).click()
    for width in [1440,414,320]:
        page.set_viewport_size({'width':width,'height':900})
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+2')
        assert '123 PRIVATE FIXTURE STREET' not in page.content() and 'PRIVATE FIXTURE NAME' not in page.content()
        expect(page.locator('[name=street],[name=zip],[name=phone]')).to_have_count(0)
    page.get_by_label('Gift name (optional)',exact=True).fill('A fan');page.get_by_label('Gift message (optional)',exact=True).fill('<b>Enjoy your gift</b>')
    page.route('https://checkout.stripe.com/**',lambda route:route.fulfill(status=200,content_type='text/html',body='<h1>Simulated Stripe checkout</h1>'))
    page.get_by_role('button',name='Continue to Stripe',exact=True).click()
    try:expect(page.get_by_role('heading',name='Simulated Stripe checkout',exact=True)).to_be_visible()
    except AssertionError:
        print('Gift handoff diagnostic:',page.url,page.locator('.azh-store-error').all_text_contents(),flush=True)
        print('Form validation:',page.locator('form').evaluate_all('forms=>forms.map(f=>({valid:f.checkValidity(),invalid:[...f.querySelectorAll(":invalid")].map(e=>e.name)}))'),flush=True)
        raise
    attempt=store.sql(app,"SELECT a.* FROM commerce_checkout_attempts a JOIN shop_model_gifts g ON g.attempt_id=a.id ORDER BY a.created_at DESC LIMIT 1")[0]
    assert store.sql(app,'SELECT COUNT(*) AS n FROM shop_order_notifications')[0]['n']==0
    payload=json.loads(store.sql(app,'SELECT payload_json FROM shop_single_checkout_payloads WHERE attempt_id=?',(attempt['id'],))[0]['payload_json'])
    assert 'shipping_address_collection' not in payload and 'PRIVATE' not in json.dumps(payload)
    session={'id':attempt['session_id'],'object':'checkout.session','livemode':False,'mode':'payment','client_reference_id':attempt['id'],'metadata':{'azh_attempt_id':attempt['id']},'currency':'usd','payment_status':'paid','payment_intent':'pi_gift_browser'+attempt['id'],'amount_subtotal':attempt['amount_cents'],'amount_total':attempt['amount_cents']+500,'total_details':{'amount_tax':0,'amount_shipping':500,'amount_discount':0}}
    raw=json.dumps({'id':'evt_gift_browser'+attempt['id'],'object':'event','livemode':False,'type':'checkout.session.completed','data':{'object':session}},separators=(',',':'));stamp=str(int(time.time()));sig=hmac.new(store.SIGNING.encode(),(stamp+'.'+raw).encode(),hashlib.sha256).hexdigest()
    for _ in range(2):assert buyer.request.post(base+'commerce-stripe-webhook.php',data=raw,headers={'Stripe-Signature':'t='+stamp+',v1='+sig,'Content-Type':'application/json'}).status==200
    assert store.sql(app,'SELECT COUNT(*) AS n FROM shop_order_notifications')[0]['n']==2
    page.goto(base+'gift-order.php?id='+attempt['id']);expect(page.locator('main')).to_contain_text('<b>Enjoy your gift</b>');expect(page.locator('blockquote b')).to_have_count(0)
    assert '123 PRIVATE FIXTURE STREET' not in page.content()
    assert other.request.get(base+'gift-order.php?id='+attempt['id']).status==404
    creator.goto(base+'gift-order.php?id='+attempt['id']);creator.get_by_label('Quantity received',exact=True).fill('1');creator.get_by_role('button',name='Update received quantity',exact=True).click();expect(creator.locator('.azh-store-success')).to_be_visible()
    page.goto(base+'gift-orders.php');expect(page.locator('[data-store-item]')).to_have_count(1)
    for c in [model,buyer,other]:c.close()
    print('Private gift delivery, buyer checkout, signed settlement, recipient acknowledgement and mobile layouts PASS',base,flush=True)

def check(browser,base,app,ids):
    journey(browser,base,app,ids['hoodie']);journey(browser,base+'studio/',app/'studio',ids['hoodie'])
store.check=check
if __name__=='__main__':store.run()
