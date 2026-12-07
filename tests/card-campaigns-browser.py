#!/usr/bin/env python3
"""Campaign and collectible workflows in real browser pages with isolated provider fixtures."""
import hashlib
import hmac
import importlib.util
import json
import re
import time
from datetime import datetime, timedelta
from pathlib import Path
from zoneinfo import ZoneInfo
from playwright.sync_api import expect

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('card_campaign_fixture', ROOT / 'tests/creative-studio-browser.py')
fixture = importlib.util.module_from_spec(spec)
spec.loader.exec_module(fixture)
store = fixture.store
SIGNING = 'whsec_campaign_browser_fixture_only'


def seed(app):
    return fixture.php_fixture(app, r"""
        az_social_save(['revision'=>0,'visibility'=>'public','handle'=>'campaign-model'],101);
        $cfg=array_replace_recursive(az_config(),['features'=>['creator_club_test_grants'=>true]]);
        file_put_contents(AZ_CONFIG_FILE,'<?php return '.var_export($cfg,true).';');$GLOBALS['az_config_cache']=$cfg;
        az_shop_payment_settings_write(['stripe_enabled'=>true,'stripe_secret_key'=>'sk_test_campaign_browser_fixture_only',
          'stripe_webhook_secret'=>'whsec_campaign_browser_fixture_only','public_base_url'=>'https://fixture.example.invalid/studio',
          'stripe_allow_live'=>false,'stripe_automatic_tax'=>false]);
        $bytes=file_get_contents(AZ_ROOT.'/assets/shop-demo-bottle-v157.webp');
        $a=az_creative_begin_upload(['checksum'=>hash('sha256',$bytes),'mime'=>'image/webp','size'=>strlen($bytes)],101);
        $p=tempnam(sys_get_temp_dir(),'campaign-asset-');file_put_contents($p,$bytes);az_creative_upload_chunk($a['id'],0,$p,101);unlink($p);
        $card=az_id();$model=az_account_user(101);$admin=az_account_user(100);
        az_creative_save(['id'=>$card,'kind'=>'card','revision'=>0,'name'=>'Browser collectible',
          'data'=>['design'=>['version'=>1,'size'=>'5x7','panels'=>[]],'faces'=>array_fill_keys(['front','left','right','back'],['$asset'=>$a['id']])]],101);
        az_creative_publish($model,['id'=>$card,'revision'=>1]);
        $edition=az_digital_submit($model,['card'=>$card,'version'=>az_creative_card($card,null)['version_id'],'title'=>'Browser collectible','priceCents'=>1000,'rights'=>true])['id'];
        $product=az_digital_review($admin,['id'=>$edition,'revision'=>1,'decision'=>'approve'])['productId'];
        $tier=az_creator_club_tier($model,'Collectible Club','Monthly greetings',1500)['id'];
        az_creator_club_review($admin,'tier',$tier,1,'approve');
        az_creator_club_test_grant($admin,102,101,$tier,30);
        echo json_encode(['product'=>$product,'edition'=>$edition,'tier'=>$tier],JSON_THROW_ON_ERROR);
    """)


def mobile(page):
    page.set_viewport_size({'width':320,'height':844})
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 2'), (page.url, 'overflow', page.evaluate('''() => [innerWidth,document.documentElement.scrollWidth, ...[...document.querySelectorAll('body,body *')].filter(e => e.scrollWidth>e.clientWidth+2 && e.clientWidth>0 && getComputedStyle(e).overflowX==='visible').slice(0,30).map(e => [e.tagName,e.className,e.scrollWidth,e.clientWidth,e.innerText?.substring(0,50)])]'''))
    assert not page.locator('body').inner_text().startswith(('Fatal error','Warning:'))


def check(browser,base,app,ids):
    keys=seed(app)
    model=store.actor(browser,base,101);admin=store.actor(browser,base,100)
    member=store.actor(browser,base,102);nonmember=store.actor(browser,base,103)
    guest=browser.new_context(viewport={'width':320,'height':844})
    creator=model.new_page();staff=admin.new_page();fan=member.new_page();visitor=guest.new_page()
    errors=[]
    for p in (creator,staff,fan,visitor):
        p.on('pageerror',lambda e:errors.append(str(e)))
    creator.goto(base+'card-campaigns.php')
    for page in (creator,staff,fan,visitor):
        page.set_viewport_size({'width':320,'height':844})
    form=creator.locator('[data-card-campaign-form]')
    expect(form).to_be_visible()
    form.get_by_label('Campaign name').fill('December collectible launch')
    form.get_by_label('Description / launch announcement').fill('Members-only December greeting announcement')
    form.get_by_label('Campaign type').select_option('monthly')
    form.get_by_label('Purchase access').select_option('club')
    form.get_by_label('Approved Club tier').select_option(keys['tier'])
    form.get_by_label('Time zone').select_option('America/Phoenix')
    now=datetime.now(ZoneInfo('America/Phoenix'))
    form.get_by_label('Start date & time').fill((now-timedelta(minutes=5)).strftime('%Y-%m-%dT%H:%M'))
    form.get_by_label('End date & time').fill((now+timedelta(days=7)).strftime('%Y-%m-%dT%H:%M'))
    form.get_by_label('Club discount (%)').fill('20')
    form.get_by_label('Browser collectible',exact=True).check()
    form.get_by_label('Include as a free Club greeting').check()
    form.get_by_label(re.compile('Publish a feed announcement')).check()
    mobile(creator)
    form.get_by_role('button',name='Submit for review').click()
    expect(creator.get_by_role('status')).to_contain_text('Campaign saved')
    campaign=store.sql(app,"SELECT * FROM creative_card_campaigns WHERE title='December collectible launch'")[0]
    cid=campaign['id'];product=keys['product'];edition=keys['edition']
    assert campaign['state']=='pending'
    assert guest.request.get(base+'card-campaign.php?id='+cid).status==404
    assert nonmember.request.get(base+'card-campaigns.php').status==403
    staff.goto(base+'card-campaigns.php?review=1&id='+cid)
    expect(staff.locator('#campaign-detail')).to_contain_text('December collectible launch')
    staff.locator('[name="commissionPercent"]').fill('25')
    staff.get_by_label(re.compile('I reviewed the exact editions')).check()
    mobile(staff)
    staff.get_by_role('button',name='Approve campaign',exact=True).click()
    expect(staff.get_by_role('status')).to_contain_text('Campaign saved')
    assert store.sql(app,'SELECT state,commission_bps FROM creative_card_campaigns WHERE id=?',(cid,))[0]=={'state':'approved','commission_bps':2500}
    visitor.goto(base+'card-campaign.php?id='+cid)
    expect(visitor.get_by_text('This purchase window is available to eligible Club members.')).to_be_visible()
    assert 'Members-only December greeting announcement' not in visitor.locator('body').inner_text()
    mobile(visitor)
    public=base+'shop-product.php?id='+product+'&digitalEdition='+edition
    visitor.goto(public)
    expect(visitor.locator('[data-card-launch]')).to_be_visible()
    assert visitor.get_by_role('link',name='Personalize digital card',exact=True).count()==0
    assert 'Members-only December greeting announcement' not in nonmember.request.get(base+'feed.php').text()
    fan.goto(base+'feed.php')
    post=fan.locator('[data-post-key="card_campaign/'+cid+'"]')
    expect(post).to_be_visible()
    expect(post).to_contain_text('Members-only December greeting announcement')
    post.get_by_role('link',name='Shop offer').click()
    expect(fan.get_by_role('heading',name='December collectible launch',exact=True)).to_be_visible()
    expect(fan.locator('[data-card-shop-product="'+product+'"]')).to_contain_text('$8.00')
    claim_link=fan.get_by_role('link',name='Claim included Club greeting')
    expect(claim_link).to_be_visible()
    reward=store.sql(app,'SELECT reward_id FROM creative_card_campaign_items WHERE campaign_id=?',(cid,))[0]['reward_id']
    claim_url=base+'club-digital-card.php?id='+reward
    mobile(fan)
    fan.get_by_role('link',name='View card in 3D',exact=True).click()
    expect(fan.locator('iframe[src*="digitalEdition="]')).to_be_visible()
    expect(fan.locator('[data-variant-price]')).to_contain_text('$8.00')
    mobile(fan)
    fan.goto(base+'user.php?id=101')
    expect(fan.locator('#profile-card-shop')).to_contain_text('Browser collectible')
    mobile(fan)
    fan.locator('#profile-card-shop').get_by_role('link',name='View storefront').click()
    expect(fan.locator('[data-card-shop-product="'+product+'"]')).to_be_visible()
    mobile(fan)
    fan.goto(base+'creator-club.php?creator=101')
    expect(fan.locator('#club-card-campaigns')).to_contain_text('December collectible launch')
    mobile(fan)
    fan.goto(claim_url)
    fan.get_by_label('To (recipient)',exact=True).fill('Club recipient')
    fan.get_by_label('From (sender)',exact=True).fill('Member')
    fan.get_by_label('Personal message',exact=True).fill('Private Club greeting')
    fan.get_by_role('button',name='Claim digital greeting',exact=True).click()
    expect(fan).to_have_url(re.compile('my-digital-cards.php'))
    claimed=store.sql(app,'SELECT * FROM creative_digital_deliveries WHERE reward_id=? AND owner_id=102',(reward,))
    assert len(claimed)==1
    fan.goto(base+'shop-checkout.php?id='+product+'&digitalEdition='+edition)
    expect(fan.locator('[data-variant-price]')).to_contain_text('$8.00')
    fan.get_by_label('To (recipient)',exact=True).fill('Purchased recipient')
    fan.get_by_label('From (sender)',exact=True).fill('Member')
    fan.get_by_label('Personal message',exact=True).fill('Private purchased greeting')
    mobile(fan)
    fan.route('https://checkout.stripe.com/**',lambda route:route.fulfill(status=200,content_type='text/html',body='<h1>Isolated payment fixture</h1>'))
    fan.get_by_role('button',name='Continue to Stripe').click()
    expect(fan).to_have_url(re.compile(r'^https://checkout.stripe.com/c/pay/'))
    attempt=store.sql(app,"SELECT * FROM commerce_checkout_attempts WHERE product_id=? AND buyer_id=102 AND state='open'",(product,))[0]
    assert attempt['unit_cents']==800 and attempt['mode']=='test' and attempt['card_campaign_id']==cid
    obj={'id':attempt['session_id'],'object':'checkout.session','mode':'payment','livemode':False,'client_reference_id':attempt['id'],
         'metadata':{'azh_attempt_id':attempt['id']},'currency':'usd','amount_subtotal':800,'amount_total':800,
         'payment_status':'paid','payment_intent':'pi_campaign_browser_fixture','total_details':{'amount_tax':0,'amount_discount':0,'amount_shipping':0}}
    raw=json.dumps({'id':'evt_campaign_browser_fixture','object':'event','livemode':False,'type':'checkout.session.completed','data':{'object':obj}},separators=(',',':'))
    stamp=str(int(time.time()));signature=hmac.new(SIGNING.encode(),(stamp+'.'+raw).encode(),hashlib.sha256).hexdigest()
    res=guest.request.post(base+'commerce-stripe-webhook.php',data=raw,headers={'Stripe-Signature':'t='+stamp+',v1='+signature,'Content-Type':'application/json'})
    assert res.ok,res.text()
    creator.goto(base+'card-sales.php')
    expect(creator.locator('[data-card-report-mode="test"]')).to_contain_text('$8.00')
    expect(creator.locator('[data-card-report-mode="live"]')).not_to_contain_text('$8.00')
    assert 'Private purchased greeting' not in creator.locator('body').inner_text()
    mobile(creator)
    assert nonmember.request.get(base+'card-sales.php').status==403
    staff.goto(base+'card-sales.php?admin=1&owner=101')
    expect(staff.locator('[data-card-report-mode="test"]')).to_contain_text('$8.00')
    mobile(staff)
    creator.goto(base+'card-campaigns.php?id='+cid)
    expect(creator.locator('#campaign-detail')).to_contain_text('Active')
    creator.get_by_role('button',name='End campaign',exact=True).click()
    expect(creator.get_by_role('status')).to_contain_text('Campaign saved')
    assert guest.request.get(base+'card-campaign.php?id='+cid).status==404
    assert member.request.get(claim_url).status==409
    fan.goto(base+'my-digital-cards.php')
    expect(fan.get_by_text('Browser collectible',exact=True).first).to_be_visible()
    assert guest.request.get(base+'digital-card.php?delivery='+claimed[0]['share_token']).ok
    assert not errors,errors
    for ctx in (model,admin,member,nonmember,guest):
        ctx.close()
    print('Campaign review, 320px storefront, audience, member feed, Club claim, checkout and earnings: PASS',base,flush=True)

if __name__=='__main__':
    store.check=check
    store.run(include_nested=True)
