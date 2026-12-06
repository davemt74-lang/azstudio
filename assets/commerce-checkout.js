/**
 * Hosted Stripe checkout connector; any dynamic shipping price is selected by
 * the server from a verified, session-bound EasyPost quote. This script never
 * reads card numbers or trusts a browser-provided shipping fee.
 */
const checkoutButtons=document.querySelectorAll('[data-stripe-checkout]');
const azCheckoutStatus=form=>form.querySelector('[data-checkout-status]')||form.querySelector('[role=status]');
const freshToken=()=>{
  const bytes=new Uint8Array(16);crypto.getRandomValues(bytes);
  return Array.from(bytes,x=>x.toString(16).padStart(2,'0')).join('');
};
async function azCheckoutStart(form,extra={}){
  if (form.dataset.digitalEdition && !form.elements?.recipient) {
    location.assign(azCheckoutPage(form,1).href); return;
  }
  if (azCheckoutRequireLogin(form, extra.quantity)) return;
  if(form.dataset.submitting==='1')return;
  const button=form.querySelector('button[type=submit]');
  const status=azCheckoutStatus(form);
  const token=form.dataset.checkoutToken||freshToken();
  form.dataset.checkoutToken=token;
  form.dataset.submitting='1';
  if(button)button.disabled=true;
  const quantityInput = form.elements?.quantity;
  const variantInput = form.elements?.variantId;
  const couponInput = form.elements?.couponCode;
  const greetingInputs = ['recipient','sender','message','animation'].map(name=>form.elements?.[name]).filter(Boolean);
  for(const field of greetingInputs)field.disabled=true;
  if (quantityInput) quantityInput.disabled = true;
  if (variantInput) variantInput.disabled = true;
  if (couponInput) couponInput.disabled = true;
  if(status)status.textContent='Creating your secure Stripe Checkout…';
  try{
    const quantity=Number(extra.quantity||form.elements?.quantity?.value||form.dataset.quantity||1);
    if(!Number.isInteger(quantity)||quantity<1||quantity>10)
      throw new Error('Choose a valid quantity.');
    const url=new URL('commerce-checkout-api.php',document.baseURI);
    const body={
      productId:form.dataset.productId,channel:form.dataset.channel||'shop',
      videoId:form.dataset.videoId||'',promotionId:form.dataset.promotionId||'',
      roomId:form.dataset.roomId||'',variantId:form.elements?.variantId?.value||form.dataset.variantId||'',quantity,clientToken:token,
      couponCode:couponInput?.value||''
    };
    if(Number(form.dataset.priceCents)>0)body.expectedUnitCents=Number(form.dataset.priceCents);
    if(form.dataset.printEdition)body.printEdition=form.dataset.printEdition;
    if(form.dataset.digitalEdition){
      body.digitalEdition=form.dataset.digitalEdition;body.quantity=1;
      body.greeting=Object.fromEntries(greetingInputs.map(field=>[field.name,field.value]));
    }
    if(form.dataset.shippingMode==='carrier'){
      if(!extra.shippingQuoteId||!extra.shippingRateId)
        throw new Error('Select a current live carrier rate before checkout.');
      body.shippingQuoteId=extra.shippingQuoteId;
      body.shippingRateId=extra.shippingRateId;
    }
    const res=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',
      headers:{'Content-Type':'application/json','X-CSRF-Token':form.dataset.csrf||''},
      body:JSON.stringify(body)});
    const answer=await res.json().catch(()=>null);
    if (res.status === 401 && answer?.loginUrl) {
      const login = new URL(answer.loginUrl, document.baseURI);
      if (login.origin === location.origin && login.pathname.endsWith('/login.php')) { location.assign(login.href); return; }
    }
    if(answer?.error?.code==='variant_required'){location.assign(azCheckoutPage(form,quantity).href);return;}
    if(!res.ok||!answer?.ok)
      throw new Error(answer?.error?.message||'Unable to create checkout.');
    const destination=new URL(answer.data?.checkoutUrl||'');
    if(destination.protocol!=='https:'||destination.hostname!=='checkout.stripe.com')
      throw new Error('Unexpected secure checkout destination.');
    window.location.assign(destination.href);
  }catch(error){
    if(status)status.textContent=error?.message||'Checkout is temporarily unavailable.';
    form.dataset.submitting='0';
    if(button)button.disabled=false;
    if(quantityInput)quantityInput.disabled=false;
    if(variantInput)variantInput.disabled=false;
    if(couponInput)couponInput.disabled=false;
    for(const field of greetingInputs)field.disabled=false;
    throw error;
  }
}
window.azCheckoutStart=azCheckoutStart;
function azCheckoutPage(form, quantity) {
  const checkout = new URL('shop-checkout.php', document.baseURI);
  checkout.searchParams.set('id', form.dataset.productId);
  checkout.searchParams.set('quantity', String(quantity || form.elements?.quantity?.value || form.dataset.quantity || 1));
  for (const key of ['channel','videoId','promotionId','roomId','variantId','printEdition','digitalEdition']) if(form.dataset[key]) checkout.searchParams.set(key, form.dataset[key]);
  return checkout;
}
function azCheckoutRequireLogin(form, quantity) {
  if (document.getElementById('azh-global-header')?.dataset.authenticated !== 'false') return false;
  location.assign(azCheckoutPage(form,quantity).href);
  return true;
}
for(const form of checkoutButtons){
  for(const name of ['recipient','sender','message','animation']){
    const field=form.elements?.[name];
    field?.addEventListener('input',()=>{if(form.dataset.submitting!=='1')delete form.dataset.checkoutToken;});
    field?.addEventListener('change',()=>{if(form.dataset.submitting!=='1')delete form.dataset.checkoutToken;});
  }
  const options=form.elements?.variantId;
  if(options){
    const update=()=>{const choice=options.selectedOptions[0];form.dataset.variantId=choice?.value||'';form.dataset.priceCents=choice?.dataset.cents||form.dataset.priceCents;form.dataset.productTitle=choice?.dataset.title||form.dataset.productTitle;delete form.dataset.checkoutToken;const quantity=form.elements?.quantity;if(quantity)quantity.max=String(Math.min(10,Number(choice?.dataset.available||10)));};
    options.addEventListener('change',update);update();
  }
  form.elements?.quantity?.addEventListener('input', () => {
    if (form.dataset.submitting !== '1') delete form.dataset.checkoutToken;
  });
  form.addEventListener('submit',event=>{
    event.preventDefault();
    if(form.dataset.submitting==='1')return;
    if(form.dataset.digitalEdition&&!form.elements?.recipient){location.assign(azCheckoutPage(form,1).href);return;}
    if (azCheckoutRequireLogin(form)) return;
    if(form.dataset.hasVariants==='1'&&!form.elements?.variantId?.value){location.assign(azCheckoutPage(form).href);return;}
    if (form.elements?.quantity) form.dataset.quantity = form.elements.quantity.value;
    if(form.dataset.shippingMode==='carrier'){
      if(!form.elements?.variantId&&form.dataset.hasVariants==='1'){location.assign(azCheckoutPage(form).href);return;}
      if(typeof window.azShippingModalOpen==='function')
        window.azShippingModalOpen(form);
      else{
        const status=azCheckoutStatus(form);
        if(status)status.textContent='Live carrier shipping is unavailable. Retry after refreshing the page.';
      }
      return;
    }
    void azCheckoutStart(form).catch(()=>{});
  });
}
