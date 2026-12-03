#!/usr/bin/env python3
"""Actual admin option editor and guest option purchase over PHP/HTTP."""
import importlib.util
from pathlib import Path
from playwright.sync_api import expect

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('cart',ROOT/'tests/shop-cart-browser.py');cart=importlib.util.module_from_spec(spec);spec.loader.exec_module(cart)
store=cart.store
base_seed=store.fixture.seed

def seed(app):
    base_seed(app)
    path=app/'includes/commerce-carriers.php';path.write_text(path.read_text().replace("if(PHP_SAPI==='cli' && isset($GLOBALS['az_carrier_test_transport'])", "if(in_array(PHP_SAPI,['cli','cli-server'],true) && isset($GLOBALS['az_carrier_test_transport'])"))
    with (app/'includes/bootstrap.php').open('a') as f:f.write('''
if(is_file(AZ_ROOT.'/.shop-hero-test-copy')){
 foreach(['API_KEY'=>'EZTK_browser_variant_fixture_123456789','FROM_NAME'=>'AZH Studio','FROM_STREET'=>'25 Origin Rd','FROM_CITY'=>'Phoenix','FROM_STATE'=>'AZ','FROM_ZIP'=>'85001','FROM_PHONE'=>'6025550184'] as $key=>$value)putenv('AZH_EASYPOST_'.$key.'='.$value);
 $GLOBALS['az_carrier_test_transport']=static fn()=>['id'=>'shp_'.az_id(),'object'=>'Shipment','mode'=>'test','rates'=>[['id'=>'rate_BROWSERUSPS123456','carrier'=>'USPS','service'=>'Priority','rate'=>'5.95','currency'=>'USD','delivery_days'=>3]]];
}
''')

def check(browser,base,app,ids):
    cart.check(browser,base,app,ids)
    staff=store.actor(browser,base,100);admin=staff.new_page();admin.goto(base+'shop-admin.php?edit='+ids['hoodie'])
    admin.get_by_role('link',name='Manage sizes, colors & stock',exact=True).click()
    options=[]
    for size,color,sku,price,stock in [('Small','Red','BROWSER-S-RED','10.00','3'),('Large','Blue','BROWSER-L-BLUE','12.00','1')]:
        editor=admin.locator('#variant-editor')
        editor.get_by_label('Size / option',exact=True).fill(size);editor.get_by_label('Color',exact=True).fill(color);editor.get_by_label('Option SKU',exact=True).fill(sku)
        editor.get_by_label('Price override (USD)',exact=True).fill(price);editor.get_by_label('On-hand units',exact=True).fill(stock);editor.get_by_label('Reason for option stock change',exact=True).fill('Verified physical option stock')
        editor.get_by_role('button',name='Save product option',exact=True).click();expect(admin.locator('.azh-store-success')).to_be_visible()
        option=store.sql(app,'SELECT * FROM shop_product_variants WHERE sku=?',(sku,))[0];options.append(option)
        admin.get_by_role('link',name='New option',exact=True).click()
    settings=admin.locator('form').filter(has=admin.locator('[name=enabled]'));settings.get_by_label('Shoppers must choose a size or color').check();settings.get_by_role('button',name='Save options setting',exact=True).click()
    expect(admin.locator('.azh-store-success')).to_be_visible()
    for width in [1440,768,390,320]:
        admin.set_viewport_size({'width':width,'height':1000});assert admin.evaluate('document.documentElement.scrollWidth<=innerWidth+2'),('Option editor overflow',width)
    guest=browser.new_context(viewport={'width':390,'height':844});page=guest.new_page();errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
    for option in options:
        page.goto(base+'shop-product.php?id='+ids['hoodie']);expect(page.locator('.azh-shop-detail-checkout')).to_contain_text('From $10.00 USD')
        purchase=page.locator('.azh-variant-purchase');purchase.locator('[data-variant-color="'+option['color_label']+'"]').click();purchase.locator('[data-variant-size="'+option['size_label']+'"]').click();purchase.get_by_role('button',name='Add selected option to cart',exact=True).click()
    expect(page.locator('[data-cart-item]')).to_have_count(2)
    assert all(any(label in text for text in page.locator('[data-cart-item]').all_inner_texts()) for label in ['Large / Blue','Small / Red'])
    page.get_by_role('link',name='Sign in to checkout',exact=True).click();page.locator('[name=email]').fill('store-103@example.invalid');page.locator('[name=password]').fill('fixture-only-password');page.get_by_role('button',name='Sign in',exact=True).click();expect(page).to_have_url(base+'cart.php')
    for width in [390,320]:
        page.set_viewport_size({'width':width,'height':900});assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+2'),('Variant cart overflow',width)
    def checkout_redirect(route):
        if route.request.method!='POST' or 'action=checkout' not in (route.request.post_data or ''):return route.continue_()
        response=route.fetch(max_redirects=0);assert response.status==303,(response.status,response.text());assert response.headers['location'].startswith('https://checkout.stripe.com/')
        route.fulfill(status=200,content_type='text/html',body='<h1>Variant Stripe fixture</h1>')
    page.route('**/cart.php*',checkout_redirect)
    page.get_by_role('button',name='Continue to Stripe',exact=True).click();expect(page.get_by_role('heading',name='Variant Stripe fixture')).to_be_visible()
    parent=store.sql(app,'SELECT * FROM shop_cart_checkouts WHERE buyer_id=103')[0];assert parent['amount_cents']==2200
    payload={'id':parent['session_id'],'client_reference_id':parent['id'],'metadata':{'azh_cart_checkout_id':parent['id']},'mode':'payment','livemode':False,'currency':'usd','payment_status':'paid','payment_intent':'pi_browservariants123456','amount_subtotal':2200,'amount_total':2200,'total_details':{'amount_shipping':0,'amount_tax':0,'amount_discount':0}}
    cart.event(guest,base,'checkout.session.completed',payload)
    page.goto(base+'shop-cart-order.php?id='+parent['id']);expect(page.locator('.azh-store-order')).to_have_count(2);expect(page.locator('main')).to_contain_text('BROWSER-S-RED');expect(page.locator('main')).to_contain_text('BROWSER-L-BLUE')
    red=store.sql(app,'SELECT * FROM shop_product_variants WHERE id=?',(options[0]['id'],))[0];blue=store.sql(app,'SELECT * FROM shop_product_variants WHERE id=?',(options[1]['id'],))[0];assert red['on_hand']==2 and blue['on_hand']==0 and red['reserved']==blue['reserved']==0
    page.goto(base+'shop-product.php?id='+ids['hoodie']);assert page.locator(f'option[value="{blue["id"]}"]').evaluate('(option)=>option.disabled')
    page.goto(base+'shop-checkout.php?id='+ids['hoodie']+'&variantId='+red['id']);expect(page.get_by_label('Size / color',exact=True)).to_have_value(red['id'])
    page.route('https://checkout.stripe.com/**',lambda route:route.fulfill(status=200,content_type='text/html',body='<h1>Single option checkout fixture</h1>'))
    page.get_by_role('button',name='Continue to Stripe',exact=True).click();expect(page.get_by_role('heading',name='Single option checkout fixture')).to_be_visible()
    single=store.sql(app,'SELECT a.*,v.variant_id FROM commerce_checkout_attempts a JOIN shop_variant_attempts v ON v.attempt_id=a.id WHERE a.buyer_id=103')[0];assert single['variant_id']==red['id'] and single['unit_cents']==1000
    admin.goto(base+'shop-admin.php?edit='+ids['hoodie']);editor=admin.locator('#shop-product-editor');editor.locator('details').evaluate('(node)=>node.open=true')
    editor.get_by_label('Collect a shipping address at Stripe Checkout',exact=True).check();editor.get_by_label('Shipping price',exact=True).select_option('carrier')
    for label,value in [('Package weight (grams)','450'),('Package length (mm)','200'),('Package width (mm)','180'),('Package height (mm)','70')]:editor.get_by_label(label,exact=True).fill(value)
    editor.get_by_role('button',name='Save product',exact=True).click();expect(admin.locator('.azh-store-success')).to_be_visible()
    page.goto(base+'shop-product.php?id='+ids['hoodie']);purchase=page.locator('.azh-variant-purchase');purchase.locator('[data-variant-color="Red"]').click();purchase.locator('[data-variant-size="Small"]').click();purchase.get_by_role('button',name='Add selected option to cart',exact=True).click()
    for key,value in {'name':'Option buyer','phone':'6025550157','street':'146 Example Rd','unit':'','city':'Phoenix','state':'AZ','zip':'85002'}.items():page.locator(f'[data-address-field={key}]').fill(value)
    page.get_by_role('button',name='Get shipping rates',exact=True).click();expect(page.locator('[data-cart-pay]')).to_be_enabled();expect(page.locator('[data-cart-quote-status]')).to_contain_text('$15.95 before tax')
    page.get_by_role('button',name='Continue to Stripe',exact=True).click();expect(page.get_by_role('heading',name='Variant Stripe fixture')).to_be_visible()
    carrier=store.sql(app,"SELECT * FROM shop_cart_checkouts WHERE buyer_id=103 AND state='open'")[0];assert carrier['shipping_cents']==595 and carrier['amount_cents']==1000
    carrier_payload={**payload,'id':carrier['session_id'],'client_reference_id':carrier['id'],'metadata':{'azh_cart_checkout_id':carrier['id']},'payment_intent':'pi_browservariantcarrier123456','amount_subtotal':1000,'amount_total':1595,'total_details':{'amount_shipping':595,'amount_tax':0,'amount_discount':0},'shipping_details':{'name':'Option buyer','address':{'line1':'146 Example Rd','line2':'','city':'Phoenix','state':'AZ','postal_code':'85002','country':'US'}}}
    cart.event(guest,base,'checkout.session.completed',carrier_payload)
    assert store.sql(app,'SELECT COUNT(*) AS n FROM commerce_shipments WHERE status=?',('exception',))[0]['n']==0
    print('Native cart address, option-bound carrier quote, selected fee, signed shipping payment and matching fulfillment address: PASS',flush=True)
    assert guest.request.get(base+'shop-variants.php?product='+ids['hoodie']).status==403
    assert not errors,errors
    print('Admin size/color/SKU editor, actual option prices, guest sign-in merge, signed SKU stock, sold-out choices and existing single checkout: PASS',flush=True)
    staff.close();guest.close()

store.fixture.seed=seed;store.check=check
if __name__=='__main__':store.run()
