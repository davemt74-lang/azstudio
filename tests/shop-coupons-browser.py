#!/usr/bin/env python3
"""Native coupon admin, guest cart, checkout, receipts and mobile acceptance.

Only disposable marked fixture copies accept the local provider responses.
"""
import importlib.util
import json
from pathlib import Path
from playwright.sync_api import expect

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('cart',ROOT/'tests/shop-cart-browser.py')
cart=importlib.util.module_from_spec(spec);spec.loader.exec_module(cart)
store=cart.store;original_seed=cart.seed

def seed(app):
    original_seed(app)
    with (app/'includes/bootstrap.php').open('a') as f:
        f.write('''
if(is_file(AZ_ROOT.'/.shop-hero-test-copy')){
 $cartProof=$GLOBALS['az_provider_stripe_test_transport'];
 $GLOBALS['az_provider_stripe_test_transport']=static function($method,$path,$params,$key)use($cartProof):array{
  if($method==='POST'&&$path==='/coupons')return $params+['object'=>'coupon','livemode'=>false];
  $result=$cartProof($method,$path,$params,$key);
  if(str_ends_with($path,'/line_items')){
   preg_match('~/checkout/sessions/(cs_[A-Za-z0-9_]+)~',$path,$m);$q=az_db()->prepare('SELECT id FROM shop_cart_checkouts WHERE session_id=?');$q->execute([$m[1]]);$use=az_coupon_use('cart',$q->fetchColumn());
   if($use){$weights=[];foreach($result['data'] as $line)$weights[$line['id']]=$line['amount_subtotal'];$allocated=az_cart_allocate((int)$use['discount_cents'],$weights);foreach($result['data'] as &$line){$line['amount_discount']=$allocated[$line['id']];$line['amount_total']-=$line['amount_discount'];}unset($line);}
  }return $result;
 };
}
''')

def create(admin,base,code,kind,value,maximum=''):
    admin.goto(base+'shop-coupons.php');form=admin.locator('#shop-coupon-editor')
    form.get_by_label('Coupon code',exact=True).fill(code);form.get_by_label('Internal name',exact=True).fill('Browser '+code)
    form.get_by_label('Discount type',exact=True).select_option(kind);form.get_by_label('Discount value (percent or USD)',exact=True).fill(value)
    form.get_by_label('Total uses per Stripe mode',exact=True).fill(maximum);form.get_by_label('State',exact=True).select_option('active')
    form.get_by_role('button',name='Save coupon',exact=True).click();expect(admin.locator('.azh-store-success')).to_be_visible()

def intercept(route):
    req=route.request
    if req.method!='POST' or 'action=checkout' not in (req.post_data or ''):return route.continue_()
    response=route.fetch(max_redirects=0)
    if response.status==303:
        assert response.headers['location'].startswith('https://checkout.stripe.com/c/pay/')
        return route.fulfill(status=200,content_type='text/html',body='<h1>Isolated coupon checkout</h1>')
    return route.fulfill(response=response)

def check(browser,base,app,ids):
    cart.check(browser,base,app,ids)
    adminctx=store.actor(browser,base,100);admin=adminctx.new_page()
    create(admin,base,'HELLO10','percent','10','1');create(admin,base,'DOLLARS5','fixed','5')
    owner=store.actor(browser,base,102);page=owner.new_page();errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
    assert owner.request.get(base+'shop-coupons.php').status==403
    assert adminctx.request.post(base+'shop-coupons.php',form={'code':'FORGED'}).status==403
    guest=browser.new_context(viewport={'width':390,'height':844});g=guest.new_page()
    second=store.sql(app,"SELECT id FROM commerce_products WHERE title='Catalog item 00'")[0]['id']
    g.goto(base+'shop-product.php?id='+second);g.get_by_role('button',name='Add to cart',exact=True).click()
    g.get_by_label('Coupon code',exact=True).fill('hello10');g.get_by_role('button',name='Apply coupon',exact=True).click();expect(g.get_by_label('Coupon code',exact=True)).to_have_value('HELLO10')
    g.get_by_role('link',name='Sign in to checkout',exact=True).click();g.locator('[name=email]').fill('store-102@example.invalid');g.locator('[name=password]').fill('fixture-only-password');g.get_by_role('button',name='Sign in',exact=True).click()
    expect(g).to_have_url(base+'cart.php');expect(g.locator('[data-coupon-summary]')).to_contain_text('HELLO10')
    g.get_by_role('button',name='Remove coupon HELLO10',exact=True).click();expect(g.locator('[data-coupon-summary]')).to_have_count(0)
    g.get_by_label('Coupon code',exact=True).fill('HELLO10');g.get_by_role('button',name='Apply coupon',exact=True).click()
    coupon=store.sql(app,"SELECT * FROM shop_coupons WHERE code='HELLO10'")[0]
    admin.goto(base+'shop-coupons.php?edit='+coupon['id']);admin.get_by_label('Discount value (percent or USD)',exact=True).fill('25');admin.get_by_role('button',name='Save coupon',exact=True).click()
    g.route('**/cart.php*',intercept);g.get_by_role('button',name='Continue to Stripe',exact=True).click();expect(g.locator('.azh-store-error')).to_contain_text('changed')
    assert not store.sql(app,"SELECT * FROM shop_coupon_uses WHERE coupon_id=?",(coupon['id'],))
    g.goto(base+'cart.php');expect(g.locator('[data-coupon-summary]')).to_contain_text('HELLO10')
    for width in [1440,768,390,320]:
        g.set_viewport_size({'width':width,'height':900});assert g.evaluate('document.documentElement.scrollWidth<=innerWidth+2'),('Coupon cart overflow',width)
    g.get_by_role('button',name='Continue to Stripe',exact=True).click();expect(g.get_by_role('heading',name='Isolated coupon checkout')).to_be_visible()
    use=store.sql(app,"SELECT * FROM shop_coupon_uses WHERE coupon_id=?",(coupon['id'],))[0];parent=store.sql(app,'SELECT * FROM shop_cart_checkouts WHERE id=?',(use['source_id'],))[0]
    assert use['status']=='held' and use['discount_cents']==parent['amount_cents']*2500//10000
    event={'id':parent['session_id'],'client_reference_id':parent['id'],'metadata':{'azh_cart_checkout_id':parent['id'],'azh_coupon_use':use['source_key']},'mode':'payment','livemode':False,'currency':'usd','payment_status':'paid','payment_intent':'pi_couponbrowser123456','amount_subtotal':parent['amount_cents'],'amount_total':parent['amount_cents']+parent['shipping_cents']-use['discount_cents'],'total_details':{'amount_discount':use['discount_cents'],'amount_shipping':parent['shipping_cents'],'amount_tax':0}}
    cart.event(guest,base,'checkout.session.completed',event)
    g.goto(base+'shop-cart-order.php?id='+parent['id']);expect(g.get_by_text('Coupon HELLO10',exact=True)).to_be_visible();expect(g.locator('[data-cart-payment-state]')).to_have_attribute('data-cart-payment-state','paid')
    assert store.sql(app,'SELECT status FROM shop_coupon_uses WHERE source_key=?',(use['source_key'],))[0]['status']=='redeemed'
    print('Native coupon admin, guest preservation, stale-term rejection, signed discounts and owned receipts: PASS',flush=True)
    page.goto(base+'shop-checkout.php?id='+ids['hoodie']);page.get_by_label('Coupon code (optional)',exact=True).fill('DOLLARS5');page.get_by_role('button',name='Apply coupon',exact=True).click();expect(page.locator('[data-coupon-status]')).to_contain_text('DOLLARS5:')
    request=[]
    def checkout(route):
        request.append(route.request.post_data_json);response=route.fetch();assert response.status==200,response.text();route.fulfill(response=response)
    page.route('**/commerce-checkout-api.php',checkout);page.route('https://checkout.stripe.com/**',lambda route:route.fulfill(status=200,content_type='text/html',body='<h1>Isolated single coupon checkout</h1>'))
    page.get_by_role('button',name='Continue to Stripe',exact=True).click();expect(page.get_by_role('heading',name='Isolated single coupon checkout')).to_be_visible()
    assert request[-1]['couponCode']=='DOLLARS5'
    single=store.sql(app,"SELECT a.* FROM commerce_checkout_attempts a JOIN shop_coupon_uses u ON u.source_id=a.id AND u.source_kind='single' WHERE u.code='DOLLARS5'")[0]
    page.goto(base+'shop-orders.php?checkout='+single['id']);expect(page.get_by_text('Coupon DOLLARS5',exact=True)).to_be_visible()
    assert not errors,errors
    admin.goto(base+'shop-coupons.php');expect(admin.locator('[data-store-item]').filter(has=admin.get_by_role('heading',name='HELLO10',exact=True))).to_contain_text('1 redeemed')
    for width in [1440,768,390,320]:
        for p,url in [(admin,'shop-coupons.php?edit='+coupon['id']),(g,'shop-cart-order.php?id='+parent['id']),(page,'shop-orders.php?checkout='+single['id'])]:
            p.set_viewport_size({'width':width,'height':900});p.goto(base+url);assert p.evaluate('document.documentElement.scrollWidth<=innerWidth+2'),('Coupon admin/receipt overflow',url,width)
            p.screenshot(path=str(store.OUT/f'coupon-{p==admin and "admin" or p==g and "cart-receipt" or "single-receipt"}-{width}.png'))
    # Enough rows to exercise native Load more without changing real data.
    script=app/'coupon-fixture-many.php';script.write_text("<?php require __DIR__.'/includes/bootstrap.php';$a=az_account_user(100);for($i=0;$i<23;$i++)az_shop_admin_mutate($a,'coupon',['code'=>'MORE-'.$i,'label'=>'More coupon '.$i,'kind'=>'fixed','valueAmount'=>100,'state'=>'draft','requestToken'=>az_id()]);")
    import subprocess
    subprocess.run(['php',str(script)],cwd=app,check=True,capture_output=True,text=True);script.unlink()
    admin.goto(base+'shop-coupons.php');expect(admin.locator('[data-store-item]')).to_have_count(20);admin.get_by_role('link',name='Load more',exact=True).click();expect(admin.locator('[data-store-item]')).to_have_count(25)
    assert len(set(admin.locator('[data-store-item]').evaluate_all('(n)=>n.map(x=>x.dataset.storeItem)')))==25
    print('Buy now coupon preview/submission, role/CSRF boundaries, Load more and 1440/768/390/320 px: PASS',flush=True)
    for ctx in [owner,guest,adminctx]:ctx.close()

store.fixture.seed=seed;store.check=check
if __name__=='__main__':store.run()
