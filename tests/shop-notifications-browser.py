#!/usr/bin/env python3
"""Native customer preferences, order bell, staff SMTP and delivery history."""
import importlib.util
import json
import uuid
import subprocess
from pathlib import Path
from playwright.sync_api import expect

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('cart',ROOT/'tests/shop-cart-browser.py');cart=importlib.util.module_from_spec(spec);spec.loader.exec_module(cart)
store=cart.store;base_seed=store.fixture.seed

def seed(app):
    base_seed(app)
    path=app/'includes/shop-mail.php';path.write_text(path.read_text().replace("if(PHP_SAPI==='cli'&&isset($GLOBALS['az_shop_mail_test_transport'])", "if(in_array(PHP_SAPI,['cli','cli-server'],true)&&isset($GLOBALS['az_shop_mail_test_transport'])"))
    with (app/'includes/bootstrap.php').open('a') as f:f.write('''
if(is_file(AZ_ROOT.'/.shop-hero-test-copy'))$GLOBALS['az_shop_mail_test_transport']=static function($mail,$buyer,$cfg):array{
 $mode=is_file(AZ_STORAGE.'/mail-fixture-mode')?trim(file_get_contents(AZ_STORAGE.'/mail-fixture-mode')):'accepted';
 file_put_contents(AZ_STORAGE.'/mail-fixture-deliveries.jsonl',json_encode(['id'=>$mail['id'],'buyer'=>$buyer['id'],'mode'=>$mode])."\\n",FILE_APPEND|LOCK_EX);
 return ['status'=>$mode,'code'=>$mode==='accepted'?'accepted':($mode==='uncertain'?'smtp_uncertain':'smtp_rejected'),'id'=>$mode==='accepted'?'fixture-queue-id':''];
};
''')

def check(browser,base,app,ids):
    cart.check(browser,base,app,ids)
    staff=store.actor(browser,base,100);admin=staff.new_page();owner=store.actor(browser,base,102);page=owner.new_page();other=store.actor(browser,base,103)
    admin.goto(base+'shop-admin.php?edit='+ids['hoodie']);product=admin.locator('#shop-product-editor');product.locator('details').evaluate('(node)=>node.open=true');product.get_by_label('Collect a shipping address at Stripe Checkout',exact=True).check();product.get_by_label('Shipping price',exact=True).select_option('free')
    for label,value in [('Package weight (grams)','450'),('Package length (mm)','200'),('Package width (mm)','180'),('Package height (mm)','70')]:product.get_by_label(label,exact=True).fill(value)
    product.get_by_role('button',name='Save product',exact=True).click();expect(admin.locator('.azh-store-success')).to_be_visible()
    page.goto(base+'shop-checkout.php?id='+ids['hoodie']);csrf=page.locator('[data-stripe-checkout]').get_attribute('data-csrf')
    response=owner.request.post(base+'commerce-checkout-api.php',data=json.dumps({'productId':ids['hoodie'],'quantity':1,'clientToken':uuid.uuid4().hex}),headers={'Content-Type':'application/json','X-CSRF-Token':csrf});assert response.status==200,response.text()
    attempt=store.sql(app,'SELECT a.* FROM commerce_checkout_attempts a WHERE a.buyer_id=102 AND NOT EXISTS(SELECT 1 FROM shop_cart_checkout_items i WHERE i.attempt_id=a.id)')[0]
    cart.event(owner,base,'checkout.session.completed',{'id':attempt['session_id'],'client_reference_id':attempt['id'],'metadata':{'azh_attempt_id':attempt['id']},'mode':'payment','livemode':False,'currency':'usd','payment_status':'paid','payment_intent':'pi_browsernotice123456','amount_subtotal':attempt['amount_cents'],'amount_total':attempt['amount_cents'],'total_details':{'amount_tax':0,'amount_discount':0,'amount_shipping':0},'shipping_details':{'name':'Order notification buyer','address':{'line1':'146 Example Rd','line2':'','city':'Phoenix','state':'AZ','postal_code':'85002','country':'US'}}})
    page.goto(base+'shop-notifications.php');expect(page.locator('[data-store-item]')).to_have_count(3)
    page.locator('#azh-aw-bell').click();expect(page.locator('#azh-aw-content')).to_contain_text('Payment confirmed');expect(page.locator('#azh-aw-content a[href^="shop-cart-order.php"]')).to_have_count(2);page.keyboard.press('Escape')
    other_page=other.new_page();other_page.goto(base+'shop-notifications.php');expect(other_page.locator('[data-store-item]')).to_have_count(0)
    assert other.request.get(base+'shop-mail-admin.php').status==403
    assert owner.request.post(base+'shop-notifications.php',form={'revision':'0'}).status==403
    page.get_by_label('Email me about my orders',exact=True).uncheck();page.get_by_role('button',name='Save order email preference',exact=True).click();expect(page.locator('.azh-store-success')).to_be_visible()
    assert store.sql(app,"SELECT COUNT(*) AS n FROM shop_order_mail WHERE buyer_id=102 AND status IN ('pending','retry_wait','blocked')")[0]['n']==0
    page.get_by_label('Email me about my orders',exact=True).check();page.get_by_role('button',name='Save order email preference',exact=True).click()
    admin.goto(base+'shop-mail-admin.php');form=admin.locator('#shop-mail-settings')
    for label,value in [('SMTP host','smtp.example.invalid'),('SMTP username','fixture-smtp-login'),('SMTP password','fixture-mail-secret-MUST-STAY-PRIVATE'),('Sender email','orders@example.invalid'),('Sender name','AZHottie'),('Public site URL','https://store.example.invalid/studio')]:form.get_by_label(label,exact=True).fill(value)
    form.get_by_label('Send order emails',exact=True).check();form.get_by_role('button',name='Save email settings',exact=True).click();expect(admin.locator('.azh-store-success')).to_be_visible();assert 'fixture-mail-secret' not in admin.content()
    expect(admin.get_by_label('SMTP password',exact=True)).to_have_value('')
    admin.get_by_role('button',name='Send test to my account email',exact=True).click();expect(admin.locator('.azh-store-note[role=status]')).to_contain_text('Accepted by mail server')
    saved=store.sql(app,"SELECT * FROM shop_order_mail WHERE kind='test'")[0];assert saved['buyer_id']==100 and saved['status']=='accepted' and saved['attempts']==1
    assert 'fixture-mail-secret' not in admin.content()
    # Native staff fulfillment changes generate customer notices atomically.
    order=store.sql(app,"SELECT s.* FROM commerce_shipments s JOIN commerce_orders o ON o.id=s.order_id WHERE o.buyer_id=102 ORDER BY s.order_id LIMIT 1")[0]
    csrf=admin.locator('#shop-mail-settings [name=csrf]').input_value()
    for decision,extra in [('pack',{}),('ship',{'carrier':'ups','trackingNumber':'TRACK-NOTICE-123456'}),('deliver',{'confirmDelivered':True})]:
        response=staff.request.post(base+'commerce-fulfillment-api.php?action=transition',data=json.dumps({'id':order['order_id'],'revision':order['revision'],'decision':decision,**extra}),headers={'Content-Type':'application/json','X-CSRF-Token':csrf})
        assert response.status==200,(response.status,response.text());order['revision']+=1
    page.reload();expect(page.locator('[data-store-item]')).to_have_count(6);expect(page.locator('main')).to_contain_text('Your order was delivered')
    admin.reload();admin.get_by_role('button',name='Process next email',exact=True).click();assert store.sql(app,"SELECT COUNT(*) AS n FROM shop_order_mail WHERE buyer_id=102 AND status='accepted'")[0]['n']==1
    (app/'storage/mail-fixture-mode').write_text('uncertain');admin.get_by_role('button',name='Send test to my account email',exact=True).click();expect(admin.locator('.azh-store-note[role=status]')).to_contain_text('Needs review')
    uncertain=admin.locator('[data-store-item]').filter(has_text='Needs review').first
    expect(uncertain.get_by_role('button',name='Retry failed email',exact=True)).to_have_count(0)
    uncertain.get_by_label("I verified this request; another copy may reach the account's current email.",exact=True).check();uncertain.get_by_role('button',name='Send another copy',exact=True).click();expect(admin.locator('.azh-store-success')).to_be_visible()
    # The runner endpoint remains private even on PHP's development server.
    count=len((app/'storage/mail-fixture-deliveries.jsonl').read_text().splitlines());assert owner.request.get(base+'includes/shop-mail-cron.php').status==404;assert len((app/'storage/mail-fixture-deliveries.jsonl').read_text().splitlines())==count
    subprocess.run(['php','-r',"require $argv[1].'/includes/bootstrap.php';$db=az_db();$db->beginTransaction();for($i=0;$i<25;$i++)az_shop_order_notice('pagination-'.$i,102,100,'paid','Older order update '.$i,'Pagination fixture.','shop-notifications.php');$db->commit();",str(app)],capture_output=True,text=True,check=True)
    page.reload();expect(page.locator('[data-store-item]')).to_have_count(20);page.get_by_role('link',name='Load more',exact=True).click();expect(page.locator('[data-store-item]')).to_have_count(31)
    assert len(set(page.locator('[data-store-item]').evaluate_all('(nodes)=>nodes.map(node=>node.dataset.storeItem)')))==31
    admin.reload();expect(admin.locator('[data-store-item]')).to_have_count(20);admin.get_by_role('link',name='Load more',exact=True).click();expect(admin.locator('[data-store-item]')).to_have_count(min(40,store.sql(app,'SELECT COUNT(*) AS n FROM shop_order_mail')[0]['n']))
    for width in [1440,768,390,320]:
        for tab in [page,admin]:
            tab.set_viewport_size({'width':width,'height':1000})
            overflow=tab.evaluate("[...document.querySelectorAll('main *')].filter(el=>el.getBoundingClientRect().right>innerWidth+2).map(el=>({tag:el.tagName,cls:el.className,text:el.textContent.slice(0,90)})).slice(0,8)")
            assert tab.evaluate('document.documentElement.scrollWidth<=innerWidth+2'),('Order email page overflow',tab.url,width,overflow)
    print('Customer bell and owned history, preferences, SMTP redaction, Send test, fulfillment notices, uncertain-send review and private runner: PASS',flush=True)
    for context in [staff,owner,other]:context.close()

store.fixture.seed=seed;store.check=check
if __name__=='__main__':store.run()
