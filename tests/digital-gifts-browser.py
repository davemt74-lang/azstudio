#!/usr/bin/env python3
"""Real gift forms, private recipient links and scheduled worker, using isolated SMTP/Stripe fixtures."""
import importlib.util
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
from pathlib import Path
import re
from urllib.parse import urljoin
from playwright.sync_api import expect

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location("gift_fixture",ROOT/"tests/creative-studio-browser.py")
fixture=importlib.util.module_from_spec(spec);spec.loader.exec_module(fixture)
store=fixture.store

def run_worker(app,clock=None):
    return fixture.php_fixture(app,"""
    $messages=[];
    $GLOBALS['az_gift_test_transport']=static function($job,$target,$cfg,$message)use(&$messages):array{
        $messages[]=['email'=>$target['email'],'href'=>$target['href'],'optout'=>$target['optout'],'subject'=>$message['subject'],'html'=>$message['html']];
        return ['status'=>'accepted','code'=>'accepted'];
    };
    $stats=az_gift_worker_run(20,isset($argv[1])?(int)$argv[1]:null);
    az_commerce_dispatch(100);
    echo json_encode(['stats'=>$stats,'messages'=>$messages],JSON_THROW_ON_ERROR);
    """,*([str(clock)] if clock is not None else []))

def queue_fields(form,email,scheduled=None):
    form.get_by_label('Recipient email',exact=True).fill(email)
    if scheduled:
        form.get_by_role('radio',name='Schedule delivery',exact=True).check()
        form.get_by_label('Time zone',exact=True).select_option('America/Phoenix')
        form.get_by_label('Delivery date and time',exact=True).fill(scheduled)
    else:form.get_by_role('radio',name='Send now',exact=True).check()
    form.get_by_label(re.compile('I confirm this address')).check()

def seed_cards(app):
    return fixture.php_fixture(app,"""
    if(session_status()!==PHP_SESSION_ACTIVE){session_id('gift-browser-fixture');session_start();}
    $_SESSION=['user_id'=>102,'password_version'=>1];
    az_social_save(['revision'=>0,'visibility'=>'public','handle'=>'gift-model'],101);
    $bytes=file_get_contents(AZ_ROOT.'/assets/shop-demo-bottle-v157.webp');
    $a=az_creative_begin_upload(['checksum'=>hash('sha256',$bytes),'mime'=>'image/webp','size'=>strlen($bytes)],101);
    $p=tempnam(sys_get_temp_dir(),'gift-field-');file_put_contents($p,$bytes);az_creative_upload_chunk($a['id'],0,$p,101);unlink($p);
    $m=['$asset'=>$a['id']];$id=az_id();az_creative_save(['id'=>$id,'kind'=>'card','revision'=>0,'name'=>'Gift fixture',
       'data'=>['design'=>['version'=>1,'size'=>'5x7','panels'=>[]],'faces'=>array_fill_keys(['front','left','right','back'],$m)]],101);
    az_creative_publish(az_account_user(101),['id'=>$id,'revision'=>1]);
    $edition=az_digital_submit(az_account_user(101),['card'=>$id,'version'=>az_creative_card($id,null)['version_id'],'title'=>'Birthday greeting','priceCents'=>1400,'rights'=>true])['id'];
    $product=az_digital_review(az_account_user(100),['id'=>$edition,'revision'=>1,'decision'=>'approve'])['productId'];
    $out=[];
    foreach(['live','test'] as $mode){
        az_shop_payment_settings_write(['stripe_enabled'=>true,'stripe_secret_key'=>'sk_'.$mode.'_gift_browser_fixture_only',
          'stripe_webhook_secret'=>'whsec_gift_browser_fixture_only','public_base_url'=>'https://fixture.example.invalid/studio',
          'stripe_allow_live'=>$mode==='live','stripe_automatic_tax'=>false]);
        $GLOBALS['az_stripe_test_transport']=static fn($payload,$attempt)=>['id'=>'cs_'.$mode.'_'.$attempt,'url'=>'https://checkout.stripe.com/c/pay/'.$attempt];
        az_stripe_checkout_start(['productId'=>$product,'digitalEdition'=>$edition,'quantity'=>1,'clientToken'=>az_id(),
          'greeting'=>['recipient'=>'Sam','sender'=>'Alex','message'=>'Private browser birthday message','animation'=>'tap']]);
        $q=az_db()->prepare("SELECT * FROM commerce_checkout_attempts WHERE buyer_id=102 AND product_id=? AND mode=? AND state='open'");$q->execute([$product,$mode]);$a=$q->fetch();$q->closeCursor();
        $raw=json_encode(['id'=>'evt_gift_browser_'.az_id(),'object'=>'event','livemode'=>$mode==='live','type'=>'checkout.session.completed','data'=>['object'=>[
          'id'=>$a['session_id'],'mode'=>'payment','livemode'=>$mode==='live','client_reference_id'=>$a['id'],'metadata'=>['azh_attempt_id'=>$a['id']],
          'amount_subtotal'=>1400,'amount_total'=>1400,'currency'=>'usd','payment_status'=>'paid','payment_intent'=>'pi_gift_browser_'.$a['id'],
          'total_details'=>['amount_tax'=>0,'amount_shipping'=>0,'amount_discount'=>0]]]],JSON_THROW_ON_ERROR);
        $stamp=time();az_stripe_webhook_receive($raw,'t='.$stamp.',v1='.hash_hmac('sha256',$stamp.'.'.$raw,'whsec_gift_browser_fixture_only'));
        $d=az_digital_intent(az_db(),$a['id']);$out[$mode]=['id'=>$d['id'],'token'=>$d['share_token'],'attempt'=>$a['id']];
    }
    echo json_encode($out,JSON_THROW_ON_ERROR);
    """)

def check(browser,base,app,ids):
    seed=seed_cards(app)
    buyer=store.actor(browser,base,102);other=store.actor(browser,base,103);admin=store.actor(browser,base,100)
    guest=browser.new_context(viewport={'width':320,'height':844})
    page=buyer.new_page();staff=admin.new_page();recipient=guest.new_page();errors=[]
    for p in (page,staff,recipient):p.on('pageerror',lambda e:errors.append(str(e)))
    card=seed['live']['id'];link=base+'digital-card.php?delivery='+seed['live']['token']
    # Missing optional gift schema cannot break any v1.80 greeting or receipt.
    lock=app/'storage/schema-migration.lock';backup=lock.with_name('schema-migration.gift-browser')
    if lock.exists():lock.rename(backup)
    lock.mkdir()
    try:
        page.goto(base+'digital-gifts.php?card='+card)
        expect(page.get_by_role('alert')).to_contain_text('temporarily unavailable')
        assert buyer.request.get(base+'my-digital-cards.php').ok and guest.request.get(link).ok and guest.request.get(base+'shop.php').ok
    finally:
        lock.rmdir()
        if backup.exists():backup.rename(lock)
    page.goto(base+'shop-orders.php?checkout='+seed['live']['attempt'])
    expect(page.get_by_role('link',name='Send or schedule greeting',exact=True)).to_have_attribute('href',re.compile(card))
    page.get_by_role('link',name='Send or schedule greeting',exact=True).click()
    expect(page.get_by_role('heading',name='Send Birthday greeting',exact=True)).to_be_visible()
    assert other.request.get(base+'digital-gifts.php?card='+card).status==404
    assert guest.request.post(base+'digital-gifts.php?card='+card,form={'action':'queue','cardId':card}).status in (200,303,401)
    assert buyer.request.post(base+'digital-gifts.php?card='+card,form={'action':'queue','cardId':card}).status==403
    assert not store.sql(app,'SELECT id FROM creative_gift_jobs')
    # 320px schedule form and actual timezone/date persistence.
    page.set_viewport_size({'width':320,'height':844})
    when=(datetime.now(ZoneInfo('America/Phoenix'))+timedelta(hours=3)).strftime('%Y-%m-%dT%H:%M')
    form=page.locator('form[data-gift-form]').first
    queue_fields(form,'first@example.invalid',when)
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
    form.get_by_role('button',name='Queue card delivery').click()
    expect(page.get_by_text('Scheduled',exact=True)).to_be_visible()
    job=store.sql(app,'SELECT * FROM creative_gift_jobs WHERE delivery_id=?',(card,))[0]
    assert job['status']=='queued' and 'first@example.invalid' not in job['recipient_ciphertext']
    assert run_worker(app)['messages']==[]
    record=page.locator('#gift-'+job['id'])
    record.get_by_text('Edit recipient or delivery time',exact=True).click()
    edit=record.locator('form[data-gift-form]')
    queue_fields(edit,'changed@example.invalid',when)
    edit.get_by_role('button',name='Save delivery',exact=True).click()
    expect(page.locator('#gift-'+job['id'])).to_contain_text('changed@example.invalid')
    page.locator('#gift-'+job['id']).get_by_role('button',name='Cancel delivery',exact=True).click()
    expect(page.locator('#gift-'+job['id'])).to_contain_text('Cancelled')
    assert run_worker(app,int(job['due_epoch'])+1)['messages']==[]
    # Queue send now but don't allow SMTP before the admin explicitly enables it.
    form=page.locator('form[data-gift-form]').first
    queue_fields(form,'recipient@example.invalid')
    form.get_by_role('button',name='Queue card delivery').click()
    worker=run_worker(app);assert worker['stats']['blocked']==1 and worker['messages']==[]
    page.reload();expect(page.get_by_text('Delivery paused',exact=True)).to_be_visible()
    staff.goto(base+'shop-mail-admin.php')
    staff.get_by_label('Send order emails',exact=True).check()
    staff.get_by_label('Enable requested digital gift emails',exact=True).check()
    for name,value in [('host','smtp.example.invalid'),('username','fixture-login'),('password','fixture-only'),('fromEmail','gifts@example.invalid'),('fromName','AZHottie'),('base','https://fixture.example.invalid/studio')]:
        staff.locator('[name="'+name+'"]').fill(value)
    staff.get_by_role('button',name='Save email settings').click()
    expect(staff.get_by_role('status').filter(has_text='Email settings saved.')).to_be_visible()
    job=store.sql(app,"SELECT * FROM creative_gift_jobs WHERE delivery_id=? AND status='blocked'",(card,))[0]
    worker=run_worker(app,int(job['next_epoch'])+1);assert worker['stats']['accepted']==1 and len(worker['messages'])==1,worker
    sent=worker['messages'][0]
    assert sent['email']=='recipient@example.invalid' and sent['href'].endswith(seed['live']['token'])
    assert 'Private browser birthday message' not in sent['html'] and 'https://fixture.example.invalid/studio/' in sent['html']
    page.reload();record=page.locator('#gift-'+job['id'])
    expect(record).to_contain_text('Sent · accepted by mail server')
    record.get_by_text('Attempt history',exact=True).click();expect(record.get_by_text('Attempt 1 · Accepted',exact=False)).to_be_visible()
    assert run_worker(app)['messages']==[]
    # Recipient reads the existing 3D greeting and voluntarily replies; no login or email address exposed.
    recipient.goto(link)
    expect(recipient.locator('#greeting-title')).to_contain_text('Sam')
    assert recipient.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
    recipient.get_by_role('link',name='Thank the sender',exact=True).click()
    expect(recipient.get_by_role('heading',name='Thank the sender')).to_be_visible()
    assert recipient.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
    assert guest.request.post(recipient.url,form={'reaction':'thanks','message':'Not confirmed'}).status==403
    assert not store.sql(app,'SELECT id FROM creative_gift_thanks')
    recipient.get_by_label('Your reply').select_option('loved')
    recipient.get_by_label('Personal note (optional)').fill('<Thank you> for thinking of me')
    recipient.get_by_role('button',name='Send thank-you',exact=True).click()
    expect(recipient.get_by_role('status')).to_contain_text('Your thank-you has been saved')
    page.reload()
    expect(page.get_by_text('<Thank you> for thinking of me',exact=True)).to_be_visible()
    assert len(store.sql(app,'SELECT id FROM creative_gift_thanks'))==1
    other_page=other.new_page();other_page.goto(base+'digital-gifts.php?view=thanks')
    expect(other_page.get_by_text('No thank-yous yet.')).to_be_visible()
    # A deliberate resend is separate; reading an opt-out link is not a mutation.
    record=page.locator('#gift-'+job['id'])
    record.get_by_text('Send another copy',exact=True).click()
    record.get_by_label('Another copy may reach this recipient.').check()
    record.get_by_role('button',name='Confirm resend',exact=True).click()
    expect(page.get_by_text('Another copy',exact=False).first).to_be_visible()
    pending=store.sql(app,"SELECT * FROM creative_gift_jobs WHERE parent_id=?",(job['id'],))[0]
    recipient.goto(base+sent['optout'])
    assert store.sql(app,"SELECT status FROM creative_gift_jobs WHERE id=?",(pending['id'],))[0]['status']=='queued'
    assert guest.request.post(recipient.url,form={}).status==403
    assert store.sql(app,"SELECT status FROM creative_gift_jobs WHERE id=?",(pending['id'],))[0]['status']=='queued'
    recipient.get_by_role('button',name='Stop future digital gift emails',exact=True).click()
    expect(recipient.get_by_role('status')).to_contain_text('blocked')
    assert run_worker(app)['messages']==[]
    assert store.sql(app,"SELECT status FROM creative_gift_jobs WHERE id=?",(pending['id'],))[0]['status']=='suppressed'
    assert guest.request.get(link).ok
    # Scheduled personal reminders work while outgoing gift mail is paused.
    staff.goto(base+'shop-mail-admin.php')
    gift_admin=staff.locator('.azh-store-panel').filter(has=staff.get_by_role('heading',name='Digital gift worker'))
    expect(gift_admin).to_contain_text('Gift email enabled')
    assert 'recipient@example.invalid' not in gift_admin.inner_text()
    gift_admin.get_by_role('button',name='Process next due gift').click()
    expect(staff.get_by_role('status').filter(has_text='Gift queue processed: 0 accepted')).to_be_visible()
    staff.get_by_label('Enable requested digital gift emails',exact=True).uncheck()
    staff.get_by_role('button',name='Save email settings').click()
    page.goto(base+'digital-gifts.php?view=occasions')
    page.get_by_label('Occasion name',exact=True).fill('Sam’s birthday')
    page.get_by_label('Occasion type',exact=True).select_option('birthday')
    page.get_by_label('Occasion date',exact=True).fill((datetime.now(ZoneInfo('America/Phoenix'))+timedelta(days=1)).strftime('%Y-%m-%d'))
    page.get_by_label('Time zone',exact=True).select_option('America/Phoenix')
    page.get_by_label('Days before occasion',exact=True).fill('7')
    page.get_by_label('Repeat yearly',exact=True).check()
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
    page.get_by_role('button',name='Save reminder',exact=True).click()
    expect(page.get_by_role('heading',name='Sam’s birthday',exact=True)).to_be_visible()
    occ=store.sql(app,'SELECT * FROM creative_gift_occasions')[0]
    worker=run_worker(app);assert worker['stats']['reminders']==1 and worker['messages']==[]
    page.reload();expect(page.get_by_text(re.compile('Last reminded for'))).to_be_visible()
    assert run_worker(app)['stats']['reminders']==0
    page.get_by_role('button',name='Pause reminder',exact=True).click()
    expect(page.get_by_text('Paused or complete',exact=False)).to_be_visible()
    page.get_by_text('Edit or resume reminder',exact=True).click()
    occasion_record=page.locator('.azh-gift-record').filter(has=page.get_by_role('heading',name='Sam’s birthday',exact=True))
    occasion_record.get_by_label('Occasion name',exact=True).fill('Sam’s annual birthday')
    occasion_record.get_by_role('button',name='Save active reminder',exact=True).click()
    expect(page.get_by_role('heading',name='Sam’s annual birthday',exact=True)).to_be_visible()
    page.get_by_text('Remove occasion',exact=True).click()
    page.get_by_role('button',name='Confirm removal',exact=True).click()
    expect(page.get_by_text('Save your first birthday',exact=False)).to_be_visible()
    # Test greeting is limited to the owning account and rotating its link cancels pending mail.
    test=seed['test']['id'];page.goto(base+'digital-gifts.php?card='+test)
    testField=page.get_by_label('Recipient email',exact=True)
    expect(testField).to_have_attribute('readonly','')
    expect(testField).to_have_value('store-102@example.invalid')
    form=page.locator('form[data-gift-form]').first
    form.get_by_role('radio',name='Schedule delivery').check()
    form.get_by_label('Time zone',exact=True).select_option('America/Phoenix')
    form.get_by_label('Delivery date and time').fill(when)
    form.get_by_label(re.compile('I confirm this address')).check()
    form.get_by_role('button',name='Queue card delivery').click()
    page.goto(base+'my-digital-cards.php')
    testPanel=page.locator('.azh-store-panel').filter(has=page.locator('a[href="digital-gifts.php?card='+test+'"]'))
    testPanel.get_by_role('button',name='Replace private link',exact=True).click()
    page.goto(base+'digital-gifts.php?card='+test)
    expect(page.get_by_text('Cancelled',exact=True)).to_be_visible()
    assert guest.request.get(base+'digital-card.php?delivery='+seed['test']['token']).status==404
    assert not errors,errors
    print("Digital gifts: 320px scheduling, ownership/CSRF, worker acceptance, opt-out, voluntary thanks, occasion reminders and test isolation PASS",base,flush=True)
    for ctx in (buyer,other,admin,guest):ctx.close()

if __name__=='__main__':
    store.check=check
    store.run(include_nested=True)
