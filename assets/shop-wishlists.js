/** Native form fallback; delegated events also cover newly loaded product cards. */
document.addEventListener('submit', async event => {
  const form=event.target.closest('[data-wishlist-save-form]');
  if(!form)return;
  event.preventDefault();
  if(form.dataset.saving==='1')return;
  const button=form.querySelector('button'),status=form.closest('[data-wishlist-save]').querySelector('[data-wishlist-status]');
  const data=new FormData(form);
  form.dataset.saving='1';button.disabled=true;status.textContent='Saving your wish…';
  try{
    const response=await fetch(new URL(form.getAttribute('action'),document.baseURI),{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'X-Requested-With':'fetch'},body:data});
    const body=await response.json().catch(()=>{throw new Error('Wishlists are temporarily unavailable. Please retry.');});
    if(!response.ok||!body.ok){
      if(body.error?.code==='request_conflict')form.elements.requestToken.value=Array.from(crypto.getRandomValues(new Uint8Array(16)),x=>x.toString(16).padStart(2,'0')).join('');
      throw new Error(body.error?.message||'Your wishlist could not be saved. Retry the same request.');
    }
    const link=document.createElement('a');link.href=new URL('wishlist.php?list='+body.data.list,document.baseURI).href;link.textContent=body.data.list==='model'?'View model wishlist':'View wishlist';
    const sameOption=(form.elements.variantId?.value||'')===(data.get('variantId')||'');
    status.replaceChildren(document.createTextNode(sameOption?(body.data.alreadySaved?'Already saved. ':'Saved. '):'Your previous selection was saved. '),link);
    if(sameOption){button.classList.add('is-saved');button.setAttribute('aria-label',body.data.list==='model'?'Saved to model wishlist':'Saved to wishlist');}
    form.elements.requestToken.value=Array.from(crypto.getRandomValues(new Uint8Array(16)),x=>x.toString(16).padStart(2,'0')).join('');
  }catch(error){status.textContent=error.message||'Your wishlist could not be saved. Retry the same request.';}
  finally{delete form.dataset.saving;button.disabled=false;}
});
