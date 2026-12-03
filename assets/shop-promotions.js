const picker=document.querySelector('[data-sale-product-picker]');
if(picker){
  const form=picker.closest('form'),scope=form.elements.scope,category=form.elements.category;
  const selected=new Map([...picker.querySelectorAll('input[type=checkbox]:checked')].map(x=>[x.value,x.dataset.title]));
  const results=picker.querySelector('[data-sale-product-results]'),chips=picker.querySelector('[data-sale-product-selected]');
  const search=picker.querySelector('[data-sale-product-search]'),more=picker.querySelector('[data-sale-product-more]');
  const input=picker.querySelector('[data-sale-product-query]'),status=picker.querySelector('[data-sale-search-status]');
  let page=1,query='',busy=false,generation=0;
  function selection(){
    chips.replaceChildren();
    for(const [id,title] of selected){
      const row=document.createElement('p'),hidden=document.createElement('input'),remove=document.createElement('button');
      hidden.type='hidden';hidden.name='productIds[]';hidden.value=id;remove.type='button';remove.className='azh-store-button';remove.textContent=`Remove ${title}`;
      remove.addEventListener('click',()=>{selected.delete(id);selection();for(const c of results.querySelectorAll('input[type=checkbox]'))if(c.value===id)c.checked=false;});
      row.append(hidden,remove);chips.append(row);
    }
  }
  function bind(box){
    box.removeAttribute('name');box.checked=selected.has(box.value);
    box.addEventListener('change',()=>{if(box.checked){if(selected.size>=100){box.checked=false;status.textContent='Select up to 100 products.';return;}selected.set(box.value,box.dataset.title);}else selected.delete(box.value);selection();});
  }
  for(const box of results.querySelectorAll('input[type=checkbox]'))bind(box);
  selection();
  const layout=()=>{picker.hidden=scope.value!=='products';category.disabled=scope.value!=='category';};scope.addEventListener('change',layout);layout();
  async function load(reset){
    if(busy)return;busy=true;search.disabled=more.disabled=true;const run=++generation,next=reset?1:page+1,term=reset?input.value:query;
    results.setAttribute('aria-busy','true');for(const box of results.querySelectorAll('input'))box.disabled=true;
    status.textContent='Finding products…';
    try{
      const url=new URL('shop-promotions-api.php',document.baseURI);url.searchParams.set('q',term);url.searchParams.set('page',String(next));
      const response=await fetch(url,{credentials:'same-origin',cache:'no-store'}),answer=await response.json();if(run!==generation)return;
      if(!response.ok||!answer?.ok)throw new Error(answer?.error?.message||'Product search unavailable.');
      if(reset)results.replaceChildren();const present=new Set([...results.querySelectorAll('input[type=checkbox]')].map(x=>x.value));
      for(const product of answer.data.items){if(present.has(product.id))continue;const label=document.createElement('label'),box=document.createElement('input');label.className='azh-store-checkbox';box.type='checkbox';box.value=product.id;box.dataset.title=product.title;bind(box);label.append(box,document.createTextNode(`${product.title} · ${product.state}`));results.append(label);present.add(product.id);}
      page=next;query=term;more.hidden=!answer.data.hasMore;status.textContent=answer.data.items.length?`${present.size} results shown. ${selected.size} selected.`:'No products match this search.';
    }catch(error){if(run===generation)status.textContent=error?.message||'Product search unavailable. Retry the same search.';}
    finally{busy=false;search.disabled=more.disabled=false;results.setAttribute('aria-busy','false');for(const box of results.querySelectorAll('input'))box.disabled=false;}
  }
  search.addEventListener('click',()=>load(true));more.addEventListener('click',()=>load(false));input.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();void load(true);}});
}
