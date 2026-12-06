#!/usr/bin/env python3
"""Digital card sales through actual PHP routes, no real payment or live service."""
import importlib.util
import hashlib
import hmac
import json
from pathlib import Path
import re
import subprocess
import time
from urllib.parse import urljoin, parse_qs, urlparse
from playwright.sync_api import expect

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location("digital_fixture",ROOT/"tests/creative-studio-browser.py")
fixture=importlib.util.module_from_spec(spec);spec.loader.exec_module(fixture)
store=fixture.store

def event(context,base,kind,obj):
    body=json.dumps({'object':'event','id':'evt_'+hashlib.sha256((kind+str(time.time_ns())).encode()).hexdigest()[:32],'livemode':False,'type':kind,'data':{'object':obj}},separators=(',',':'))
    stamp=str(int(time.time()));sig=hmac.new(store.SIGNING.encode(),(stamp+'.'+body).encode(),hashlib.sha256).hexdigest()
    res=context.request.post(base+'commerce-stripe-webhook.php',data=body,headers={'Content-Type':'application/json','Stripe-Signature':f't={stamp},v1={sig}'})
    assert res.status==200,(res.status,res.text())

def personalize(form,message):
    form.get_by_label('To (recipient)',exact=True).fill('Sam')
    form.get_by_label('From (sender)',exact=True).fill('Alex')
    form.get_by_label('Personal message',exact=True).fill(message)
    form.get_by_label('Opening animation',exact=True).select_option('tap')

def check(browser,base,app,ids):
    # Real published design assets. No network/provider calls in setup.
    movie=app/"storage"/"digital-fixture.mp4"
    subprocess.run(["ffmpeg","-loglevel","error","-y","-f","lavfi","-i","color=size=128x72:rate=10",
                    "-t","0.5","-an","-c:v","libx264","-pix_fmt","yuv420p",str(movie)],check=True)
    seed=fixture.php_fixture(app,"""
    az_social_save(['revision'=>0,'visibility'=>'public','handle'=>'digital-creator'],101);
    $bytes=file_get_contents(AZ_ROOT.'/assets/shop-demo-bottle-v157.webp');
    $a=az_creative_begin_upload(['checksum'=>hash('sha256',$bytes),'mime'=>'image/webp','size'=>strlen($bytes)],101);
    $p=tempnam(sys_get_temp_dir(),'digital-card-fixture-');file_put_contents($p,$bytes);
    az_creative_upload_chunk($a['id'],0,$p,101);unlink($p);
    $m=['$asset'=>$a['id']];$card=az_id();$clip=az_id();
    $movie=file_get_contents(AZ_STORAGE.'/digital-fixture.mp4');
    $v=az_creative_begin_upload(['checksum'=>hash('sha256',$movie),'mime'=>'video/mp4','size'=>strlen($movie)],101);
    $p=tempnam(sys_get_temp_dir(),'digital-video-fixture-');file_put_contents($p,$movie);
    az_creative_upload_chunk($v['id'],0,$p,101);unlink($p);
    az_creative_save(['id'=>$card,'kind'=>'card','name'=>'Design for sharing','revision'=>0,
       'data'=>['design'=>['version'=>1,'size'=>'5x7','panels'=>[]],'faces'=>array_fill_keys(['front','left','right','back'],$m),
       'media'=>['clips'=>[['id'=>$clip,'file'=>['$asset'=>$v['id']]]],'hotspots'=>['left'=>[['clip'=>$clip,'x'=>0,'y'=>0,'w'=>1,'h'=>1]]]]]],101);
    az_creative_publish(az_account_user(101),['id'=>$card,'revision'=>1,'protectVideos'=>true,'password'=>'fixture-unlock-123']);
    $tier=az_creator_club_tier(az_account_user(101),'Digital Club','Fixture benefit',1500)['id'];
    az_creator_club_review(az_account_user(100),'tier',$tier,1,'approve');
    echo json_encode(['card'=>$card,'tier'=>$tier,'asset'=>$a['id'],'clip'=>$clip]);
    """)
    card,tier=seed['card'],seed['tier']
    creator=store.actor(browser,base,101);admin=store.actor(browser,base,100)
    buyer=store.actor(browser,base,102);other=store.actor(browser,base,103)
    guest=browser.new_context(viewport={'width':390,'height':844})
    buyer.grant_permissions(['clipboard-read','clipboard-write'])
    page=creator.new_page();staff=admin.new_page();public=guest.new_page();customer=buyer.new_page()
    errors=[]
    for p in [page,staff,public,customer]:p.on('pageerror',lambda e:errors.append(str(e)))
    # Existing site must survive an unavailable optional migration.
    lock=app/'storage/schema-migration.lock';backup=lock.with_name('schema-migration.digital-fixture')
    if lock.exists():lock.rename(backup)
    lock.mkdir()
    try:
        page.goto(base+'digital-card-store.php')
        expect(page.get_by_role('alert')).to_contain_text('temporarily unavailable')
        assert guest.request.get(base+'shop.php').ok
        assert creator.request.get(base+'creative-studio.php?tool=cards').ok
    finally:
        lock.rmdir()
        if backup.exists():backup.rename(lock)
    # Configure fixture-only hosted checkout through the real admin form.
    staff.goto(base+'shop-payments.php')
    staff.get_by_label('Public site URL',exact=True).fill('https://store.example.invalid/studio')
    staff.get_by_label('Stripe secret key',exact=True).fill(store.SECRET)
    staff.get_by_label('Webhook signing secret',exact=True).fill(store.SIGNING)
    staff.get_by_role('button',name='Save Stripe settings',exact=True).click()
    page.goto(base+'digital-card-store.php')
    page.get_by_label('Published card').select_option(card)
    page.get_by_label('Listing title').fill('Digital birthday greeting')
    page.get_by_label('Price (USD)').fill('14.00')
    page.get_by_label('Description',exact=True).fill('A personal animated greeting')
    page.get_by_label(re.compile('I own or have permission')).check()
    page.get_by_role('button',name='Submit digital listing for review').click()
    expect(page.get_by_role('status').filter(has_text='Digital store updated.')).to_be_visible()
    edition=store.sql(app,'SELECT id FROM creative_digital_editions WHERE card_id=?',(card,))[0]['id']
    assert guest.request.get(base+'creator-card.php?digitalEdition='+edition).status==404
    assert guest.request.get(base+'creative-media.php?digitalEdition='+edition+'&face=front').status==404
    staff.goto(base+'shop-digital-reviews.php')
    expect(staff.get_by_role('heading',name='Digital birthday greeting',exact=True)).to_be_visible()
    staff.get_by_role('link',name='Review exact artwork').click()
    expect(staff.locator('#profile-scene')).to_be_visible()
    staff.go_back()
    staff.get_by_role('button',name='Approve & list in Shop').click()
    expect(staff.get_by_role('status').filter(has_text='Review saved.')).to_be_visible()
    product=store.sql(app,'SELECT product_id FROM creative_digital_products WHERE edition_id=?',(edition,))[0]['product_id']
    product_url=base+'shop-product.php?id='+product+'&digitalEdition='+edition
    category=store.sql(app,'SELECT category FROM commerce_product_catalog WHERE product_id=?',(product,))[0]['category']
    public.goto(base+'shop.php?category='+category)
    tile=public.locator('[data-shop-product]').filter(has=public.get_by_role('heading',name='Digital birthday greeting',exact=True))
    expect(tile.locator('img').first).to_have_attribute('src',re.compile(edition+'.*face=front'))
    expect(tile.locator('img').first).to_have_css('object-fit','contain')
    public.goto(product_url)
    preview=public.frame_locator('[data-gallery-print-view]')
    expect(preview.locator('#profile-scene')).to_be_visible()
    expect(preview.locator('#profile-3d')).to_have_attribute('aria-pressed','true')
    preview.get_by_role('button',name='Open',exact=True).click()
    expect(preview.get_by_role('button',name='Open',exact=True)).to_have_attribute('aria-pressed','true')
    for width in (390,320):
        public.set_viewport_size({'width':width,'height':844})
        assert public.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
        assert preview.locator('main').evaluate('main => main.scrollHeight <= innerHeight + 2')
    assert public.locator('[data-cart-add]').count()==0
    expect(public.get_by_role('link',name='Personalize digital card',exact=True)).to_be_visible()
    public.get_by_role('link',name='Personalize digital card',exact=True).click()
    expect(public).to_have_url(re.compile('login.php.*return='))
    assert edition in public.url
    public.goto(base+'creator-card.php?id='+card)
    expect(public.get_by_role('link',name='Personalize digital card',exact=True)).to_have_attribute('href',re.compile(edition))
    # Profile discovery and Club reward management are part of native routes.
    customer.goto(base+'user.php?id=101')
    expect(customer.get_by_text('Digital greeting · $14.00',exact=True)).to_be_visible()
    page.goto(base+'digital-card-store.php#club-rewards')
    page.get_by_label('Digital listing',exact=True).select_option(edition)
    page.get_by_label('Approved Club tier',exact=True).select_option(tier)
    page.get_by_role('button',name='Offer Club reward',exact=True).click()
    expect(page.get_by_role('status').filter(has_text='Digital store updated.')).to_be_visible()
    reward=store.sql(app,'SELECT id FROM creative_digital_rewards WHERE edition_id=?',(edition,))[0]['id']
    assert other.request.get(base+'club-digital-card.php?id='+reward).status==404
    # Explicit test access only in this disposable installation.
    fixture.php_fixture(app,"""
    $cfg=az_config();$cfg['features']['creator_club_test_grants']=true;
    file_put_contents(AZ_CONFIG_FILE,'<?php return '.var_export($cfg,true).';');
    $GLOBALS['az_config_cache']=$cfg;
    az_creator_club_test_grant(az_account_user(100),103,101,$argv[1],7);
    """,tier)
    club=other.new_page();club.goto(base+'creator-club.php?creator=101')
    club.get_by_role('link',name='Claim digital greeting',exact=True).click()
    personalize(club,'Club greeting')
    club.get_by_role('button',name='Claim digital greeting',exact=True).click()
    expect(club.get_by_role('heading',name='Digital birthday greeting',exact=True)).to_be_visible()
    reward_link=club.locator('[data-digital-share]').input_value()
    assert guest.request.get(urljoin(base,reward_link)).ok
    assert not store.sql(app,"SELECT order_id FROM creative_digital_deliveries WHERE source='reward' AND order_id IS NOT NULL")
    fixture.php_fixture(app,"""
    az_db()->prepare('UPDATE creator_club_entitlements SET revoked_at=? WHERE fan_id=103')->execute([az_now()]);
    """)
    assert guest.request.get(urljoin(base,reward_link)).status==404
    # Native live feature routes the buyer to the same personalization form,
    # and retains channel / room attribution instead of opening Stripe early.
    csrf=admin.request.get(base+'creative-studio-api.php?action=settings').json()['data']['csrf']
    headers={'X-CSRF-Token':csrf}
    start=admin.request.post(base+'live-api.php?action=start',headers=headers,data={'title':'Digital card launch'})
    assert start.ok,start.text()
    feature=admin.request.post(base+'commerce-api.php?action=featureLive',headers=headers,data={'productId':product})
    assert feature.ok,feature.text()
    customer.goto(base+'live.php')
    expect(customer.get_by_role('button',name='Personalize digital card',exact=True)).to_be_visible()
    customer.get_by_role('button',name='Personalize digital card',exact=True).click()
    expect(customer).to_have_url(re.compile('shop-checkout.php.*digitalEdition='))
    form=customer.locator('[data-stripe-checkout]')
    expect(form).to_have_attribute('data-channel','live')
    expect(form).to_have_attribute('data-digital-edition',edition)
    assert form.locator('[name=quantity]').count()==0
    assert 'roomId=' in customer.url
    customer.set_viewport_size({'width':320,'height':844})
    assert customer.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
    personalize(form,'Birthday wishes <safe text>')
    customer.route('https://checkout.stripe.com/**',lambda route:route.fulfill(status=200,content_type='text/html',body='<h1>Isolated digital Stripe fixture</h1>'))
    with customer.expect_request('**/commerce-checkout-api.php') as req:
        form.get_by_role('button',name='Continue to Stripe').click()
    sent=req.value.post_data_json
    assert sent['digitalEdition']==edition and sent['greeting']['recipient']=='Sam' and sent['quantity']==1,sent
    expect(customer.get_by_role('heading',name='Isolated digital Stripe fixture')).to_be_visible()
    attempt=store.sql(app,'SELECT * FROM commerce_checkout_attempts WHERE product_id=?',(product,))[0]
    assert attempt['channel']=='live' and attempt['shipping_fee_cents']==0 and attempt['fulfillment_method']=='none'
    customer.goto(base+'my-digital-cards.php')
    expect(customer.get_by_role('heading',name='No greetings yet')).to_be_visible()
    intent='pi_digital_browser_'+attempt['id']
    session={'id':attempt['session_id'],'mode':'payment','livemode':False,'client_reference_id':attempt['id'],'metadata':{'azh_attempt_id':attempt['id']},'currency':'usd',
      'amount_subtotal':attempt['amount_cents'],'amount_total':attempt['amount_cents'],'payment_status':'paid','payment_intent':intent,
      'total_details':{'amount_discount':0,'amount_shipping':0,'amount_tax':0}}
    event(buyer,base,'checkout.session.completed',session)
    customer.goto(base+'shop-orders.php?checkout='+attempt['id'])
    expect(customer.get_by_role('link',name='Open My digital cards')).to_be_visible()
    customer.get_by_role('link',name='Open My digital cards').click()
    expect(customer.get_by_role('heading',name='Digital birthday greeting',exact=True)).to_be_visible()
    token=store.sql(app,'SELECT share_token FROM creative_digital_deliveries WHERE attempt_id=?',(attempt['id'],))[0]['share_token']
    link=customer.locator('[data-digital-share]').input_value()
    assert token in link
    customer.get_by_role('button',name='Copy link',exact=True).click()
    expect(customer.locator('[data-digital-copy-status]')).to_have_text('Link copied.')
    assert customer.evaluate('navigator.clipboard.readText()')==urljoin(base,link)
    recipient=guest.new_page();recipient.on('pageerror',lambda e:errors.append(str(e)))
    recipient.goto(urljoin(base,link))
    expect(recipient.locator('#greeting-title')).to_have_text('A card for Sam')
    recipient.locator('#greeting-open').click()
    expect(recipient.locator('#greeting-message')).to_have_text('Birthday wishes <safe text>')
    recipient.locator('#profile-flat').click()
    expect(recipient.locator('#profile-flat-view')).to_be_visible()
    face=recipient.locator('#profile-flat-view img').first.get_attribute('src')
    assert guest.request.get(urljoin(base,face)).ok and 'delivery='+token in face
    clip_api=base+'creative-card-video.php?delivery='+token+'&clip='+seed['clip']
    video_url=base+'creative-media.php?delivery='+token+'&clip='+seed['clip']
    assert guest.request.get(video_url).status==404
    assert guest.request.post(clip_api,data={'password':'incorrect'}).status==403
    unlock=guest.request.post(clip_api,data={'password':'fixture-unlock-123'})
    assert unlock.ok and urljoin(base,unlock.json()['url'])==video_url
    assert guest.request.get(video_url,headers={'Range':'bytes=0-31'}).status==206

    assert guest.request.get(base+'creative-media.php?id='+seed['asset']).status in (401,403)
    assert not store.sql(app,'SELECT order_id FROM commerce_shipments WHERE order_id IN (SELECT order_id FROM creative_digital_deliveries)')
    assert not store.sql(app,'SELECT order_id FROM creative_print_orders')
    other_page=other.new_page();other_page.goto(base+'my-digital-cards.php')
    expect(other_page.get_by_text('Access unavailable',exact=False)).to_be_visible()
    assert other_page.locator('[data-digital-share]').count()==0
    assert 'Birthday wishes <safe text>' not in other_page.locator('body').inner_text()
    customer.get_by_text('Edit personalization',exact=True).click()
    customer.get_by_label('Personal message',exact=True).fill('Updated greeting')
    customer.get_by_role('button',name='Save greeting',exact=True).click()
    recipient.reload()
    recipient.locator('#greeting-open').click()
    expect(recipient.locator('#greeting-message')).to_have_text('Updated greeting')
    customer.get_by_role('button',name='Replace private link',exact=True).click()
    assert guest.request.get(urljoin(base,link)).status==404 and guest.request.get(urljoin(base,face)).status==404
    assert guest.request.get(video_url).status==404 and guest.request.post(clip_api,data={'password':'fixture-unlock-123'}).status==404
    new_link=customer.locator('[data-digital-share]').input_value()
    assert guest.request.get(urljoin(base,new_link)).ok
    event(buyer,base,'charge.refunded',{'object':'charge','payment_intent':intent,'amount':attempt['amount_cents'],'amount_refunded':attempt['amount_cents']})
    assert guest.request.get(urljoin(base,new_link)).status==404
    customer.reload();expect(customer.get_by_text('Access unavailable',exact=False)).to_be_visible()
    assert not errors,errors
    print("Digital approval, cover + mobile 3D, native Live checkout, webhook delivery, editable/revocable recipient links and refund access: PASS",base,flush=True)
    for context in (creator,admin,buyer,other,guest):context.close()

if __name__=='__main__':
    store.check=check
    store.run(include_nested=True)
