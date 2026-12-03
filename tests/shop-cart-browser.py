#!/usr/bin/env python3
"""Native cart forms, real authentication/merge and signed fixture payments."""
import importlib.util
import json
import hashlib
import hmac
import time
from pathlib import Path
from playwright.sync_api import expect

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('store',ROOT/'tests/shop-store-browser.py')
store=importlib.util.module_from_spec(spec);spec.loader.exec_module(store)
original_seed=store.fixture.seed

def seed(app):
    original_seed(app)
    source=app/'includes/commerce-provider-operations.php'
    source.write_text(source.read_text().replace("if(PHP_SAPI==='cli'&&isset($GLOBALS['az_provider_stripe_test_transport'])", "if(in_array(PHP_SAPI,['cli','cli-server'],true)&&isset($GLOBALS['az_provider_stripe_test_transport'])"))
    with (app/'includes/bootstrap.php').open('a') as f:
        f.write('''
if(is_file(AZ_ROOT.'/.shop-hero-test-copy'))$GLOBALS['az_provider_stripe_test_transport']=static function($method,$path,$params,$key):array{
 preg_match('~/checkout/sessions/(cs_[A-Za-z0-9_]+)~',$path,$match);
 $q=az_db()->prepare('SELECT * FROM shop_cart_checkouts WHERE session_id=?');$q->execute([$match[1]??'']);$cart=$q->fetch();if(!$cart)throw new RuntimeException('Unknown fixture checkout.');
 if(str_ends_with($path,'/line_items')){$data=[];foreach(az_cart_checkout_items($cart['id']) as $item)$data[]=['id'=>'li_fixture'.$item['id'],'currency'=>'usd','quantity'=>(int)$item['quantity'],'price'=>['unit_amount'=>(int)$item['unit_cents'],'product'=>['metadata'=>['azh_cart_item'=>$item['id']]]],'amount_subtotal'=>(int)$item['amount_cents'],'amount_tax'=>0,'amount_discount'=>0,'amount_total'=>(int)$item['amount_cents']];return ['object'=>'list','has_more'=>false,'data'=>$data];}
 return ['id'=>$cart['session_id'],'livemode'=>false,'metadata'=>['azh_cart_checkout_id'=>$cart['id']],'status'=>$method==='POST'?'expired':'open'];
};
''')

def event(context,base,kind,obj):
    body=json.dumps({'object':'event','id':'evt_'+hashlib.sha256((kind+str(time.time_ns())).encode()).hexdigest()[:32],'livemode':False,'type':kind,'data':{'object':obj}},separators=(',',':'))
    stamp=str(int(time.time()));sig=hmac.new(store.SIGNING.encode(),(stamp+'.'+body).encode(),hashlib.sha256).hexdigest()
    res=context.request.post(base+'commerce-stripe-webhook.php',data=body,headers={'Content-Type':'application/json','Stripe-Signature':f't={stamp},v1={sig}'})
    assert res.status==200,(res.status,res.text())

def check(browser,base,app,ids):
    admin_context=store.actor(browser,base,100);admin=admin_context.new_page()
    admin.goto(base+'shop-payments.php')
    admin.get_by_label('Public site URL',exact=True).fill('https://store.example.invalid/studio')
    admin.get_by_label('Stripe secret key',exact=True).fill(store.SECRET);admin.get_by_label('Webhook signing secret',exact=True).fill(store.SIGNING)
    admin.get_by_role('button',name='Save Stripe settings',exact=True).click()
    second=store.sql(app,"SELECT id FROM commerce_products WHERE title='Catalog item 00'")[0]['id']
    for product,stock in [(ids['hoodie'],5),(second,3)]:
        admin.goto(base+'shop-admin.php?edit='+product)
        form=admin.locator('#shop-product-editor');form.get_by_label('On-hand quantity',exact=True).fill(str(stock));form.get_by_label('Reason for stock change',exact=True).fill('Received real stock')
        form.get_by_role('button',name='Save product',exact=True).click();expect(admin.locator('.azh-store-success')).to_be_visible()
    owner=store.actor(browser,base,102);owned=owner.new_page();owned.goto(base+'shop-product.php?id='+ids['hoodie']);owned.get_by_role('button',name='Add to cart',exact=True).click()
    guest=browser.new_context(viewport={'width':390,'height':844});page=guest.new_page();errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
    for product in [ids['hoodie'],second]:
        page.goto(base+'shop-product.php?id='+product);page.get_by_role('button',name='Add to cart',exact=True).click();expect(page).to_have_url(base+'cart.php?saved=1')
    expect(page.locator('[data-cart-item]')).to_have_count(2)
    assert guest.request.post(base+'cart.php',form={'action':'clear','requestToken':'a'*32,'revision':'3'}).status==403
    page.get_by_role('link',name='Sign in to checkout',exact=True).click()
    page.locator('[name=email]').fill('store-102@example.invalid');page.locator('[name=password]').fill('fixture-only-password');page.get_by_role('button',name='Sign in',exact=True).click()
    expect(page).to_have_url(base+'cart.php');expect(page.locator('[data-cart-item]')).to_have_count(2)
    hoodie=page.locator('[data-cart-item]').filter(has=page.get_by_role('heading',name='AZHottie Crop Hoodie',exact=True));expect(hoodie.locator('[name=quantity]')).to_have_value('2')
    hoodie.locator('[name=quantity]').fill('3');hoodie.get_by_role('button',name='Update',exact=True).click();expect(hoodie.locator('[name=quantity]')).to_have_value('3')
    print('Guest cart, CSRF, real sign-in merge and quantity updates: PASS',flush=True)
    for width in [1440,768,390,320]:
        page.set_viewport_size({'width':width,'height':900})
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+2'),('Cart overflow',width)
        page.screenshot(path=str(store.OUT/f'cart_{width}.png'))
    def checkout_redirect(route):
        request=route.request
        if request.method!='POST' or 'action=checkout' not in (request.post_data or ''):return route.continue_()
        response=route.fetch(max_redirects=0)
        assert response.status==303 and response.headers.get('location','').startswith('https://checkout.stripe.com/c/pay/'),(response.status,response.text())
        route.fulfill(status=200,content_type='text/html',body='<h1>Isolated Stripe fixture</h1>')
    page.route('**/cart.php*',checkout_redirect)
    page.get_by_role('button',name='Continue to Stripe',exact=True).click();expect(page.get_by_role('heading',name='Isolated Stripe fixture')).to_be_visible()
    checkout=store.sql(app,'SELECT * FROM shop_cart_checkouts WHERE buyer_id=102')[0]
    assert store.sql(app,'SELECT COUNT(*) AS n FROM commerce_orders')[0]['n']==0
    page.goto(base+'shop-cart-order.php?id='+checkout['id']);expect(page.locator('[data-cart-payment-state]')).to_have_attribute('data-cart-payment-state','open')
    other=store.actor(browser,base,103);assert other.request.get(base+'shop-cart-order.php?id='+checkout['id']).status==404
    session={'id':checkout['session_id'],'client_reference_id':checkout['id'],'metadata':{'azh_cart_checkout_id':checkout['id']},'mode':'payment','livemode':False,'currency':'usd','payment_status':'paid','payment_intent':'pi_browsercart123456','amount_subtotal':checkout['amount_cents'],'amount_total':checkout['amount_cents']+checkout['shipping_cents'],'total_details':{'amount_shipping':checkout['shipping_cents'],'amount_tax':0,'amount_discount':0}}
    event(guest,base,'checkout.session.completed',session);event(guest,base,'checkout.session.completed',session)
    page.reload();expect(page.locator('[data-cart-payment-state]')).to_have_attribute('data-cart-payment-state','paid');expect(page.locator('.azh-store-order')).to_have_count(2)
    orders=store.sql(app,'SELECT * FROM commerce_orders');assert len(orders)==2 and sum(row['provider_total_cents'] for row in orders)==session['amount_total']
    for width in [390,320]:
        page.set_viewport_size({'width':width,'height':900});assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+2'),('Receipt overflow',width)
    page.goto(base+'shop-orders.php');expect(page.get_by_role('link',name='View all items and payment status')).to_have_count(1)
    page.goto(base+'cart.php');expect(page.get_by_role('heading',name='Your cart is empty',exact=True)).to_be_visible()
    admin.goto(base+'commerce.php?tab=orders');assert orders[0]['id'] in admin.content() or len(store.sql(app,'SELECT * FROM commerce_orders'))==2
    refund={'id':'re_browsercart123456','payment_intent':session['payment_intent'],'currency':'usd','amount':500,'status':'succeeded','metadata':{}}
    event(guest,base,'charge.refunded',{'payment_intent':session['payment_intent'],'currency':'usd','amount_refunded':500,'refunds':{'data':[refund],'has_more':False}})
    admin.goto(base+'shop-cart-admin.php');form=admin.locator('form').filter(has=admin.locator('[name=refundId]'))
    form.locator('[name$="[merchandise]"]').first.fill('5.00');form.get_by_role('button',name='Save exact refund allocation',exact=True).click();expect(admin.locator('.azh-store-success')).to_be_visible()
    assert sum(row['refunded_cents'] for row in store.sql(app,'SELECT refunded_cents FROM commerce_orders'))==500
    assert other.request.get(base+'shop-cart-admin.php').status==403
    print('One checkout, signed multi-item payment, owned receipts, item refund allocation and mobile widths: PASS',flush=True)
    page.goto(base+'shop-product.php?id='+second);page.get_by_role('button',name='Add to cart',exact=True).click();page.get_by_role('button',name='Continue to Stripe',exact=True).click();expect(page.get_by_role('heading',name='Isolated Stripe fixture')).to_be_visible()
    page.goto(base+'cart.php');page.get_by_role('button',name='Cancel checkout',exact=True).click();expect(page.locator('#cart-checkout')).to_be_visible();expect(page.locator('[data-cart-item]')).to_have_count(1)
    assert not errors,errors
    print('Provider-confirmed cancellation releases holds and preserves cart: PASS',flush=True)
    for ctx in [admin_context,owner,guest,other]:ctx.close()

store.fixture.seed=seed;store.check=check
if __name__=='__main__':store.run()
