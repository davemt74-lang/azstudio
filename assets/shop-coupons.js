for(const form of document.querySelectorAll('[data-stripe-checkout]')){
  const input=form.elements?.couponCode;
  const preview=form.querySelector('[data-coupon-preview]');
  const summary=form.querySelector('[data-coupon-status]');
  if(!input||!preview||!summary)continue;
  let generation=0;
  const invalidate=()=>{generation++;summary.textContent='';if(form.dataset.submitting!=='1')delete form.dataset.checkoutToken;};
  for(const field of [input,form.elements?.quantity,form.elements?.variantId])field?.addEventListener('input',invalidate);
  preview.addEventListener('click',async()=>{
    const run=++generation;preview.disabled=true;summary.textContent='Checking coupon…';
    try{
      const response=await fetch(new URL('shop-discount-api.php',document.baseURI),{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json','X-CSRF-Token':form.dataset.csrf||''},body:JSON.stringify({productId:form.dataset.productId,variantId:form.elements?.variantId?.value||'',quantity:Number(form.elements?.quantity?.value||1),couponCode:input.value})});
      const answer=await response.json();if(run!==generation)return;
      if(!response.ok||!answer?.ok)throw new Error(answer?.error?.message||'Coupon could not be checked.');
      const d=answer.data;const dollars=n=>new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'}).format(n/100);
      input.value=d.code;form.dataset.priceCents=String(d.unitCents);
      summary.textContent=d.code?`${d.code}: −${dollars(d.discountCents)}. Items after coupon ${dollars(d.netCents)}; shipping and tax are separate.`:'No coupon applied.';
    }catch(error){if(run===generation)summary.textContent=error?.message||'Coupon could not be checked.';}
    finally{preview.disabled=false;}
  });
}
