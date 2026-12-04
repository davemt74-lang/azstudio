/** v1.56: presentation only. Product checkout still uses existing verified commerce modules. */
const initializedShops=new WeakSet();
function initializeShop(shop){
  if(!shop||initializedShops.has(shop))return;
  initializedShops.add(shop);
  if (shop.dataset.serverCatalog === 'true') return;
  const items=[...shop.querySelectorAll('[data-shop-product]')];
  const grid=shop.querySelector('#azh-shop-products');
  const query=shop.querySelector('#azh-shop-query');
  const sort=shop.querySelector('#azh-shop-sort');
  const count=shop.querySelector('#azh-shop-count');
  const empty=shop.querySelector('#azh-shop-no-matches');
  let current='all';
  const normalize=s=>String(s||'').toLocaleLowerCase().normalize('NFKC').trim();
  function update(){
    if(!grid)return;
    const search=normalize(query?.value),sortMode=sort?.value||'featured';
    const visible=items.filter(item=>{
      const matches=(current==='all'||item.dataset.category===current) && normalize(item.dataset.search).includes(search);
      item.hidden=!matches;
      return matches;
    });
    const ordered=[...items].sort((a,b)=>{
      if(sortMode==='price-low')return Number(a.dataset.price)-Number(b.dataset.price);
      if(sortMode==='price-high')return Number(b.dataset.price)-Number(a.dataset.price);
      if(sortMode==='name')return a.dataset.title.localeCompare(b.dataset.title);
      return Number(b.dataset.featured)-Number(a.dataset.featured);
    });
    for(const item of ordered)grid.append(item);
    if(count)count.textContent=visible.length+' '+(visible.length===1?'product':'products')+' shown';
    if(empty)empty.hidden=visible.length!==0 || items.length===0;
  }
  for(const button of shop.querySelectorAll('[data-shop-filter]'))button.addEventListener('click',()=>{
    current=button.dataset.shopFilter;
    for(const chip of shop.querySelectorAll('[data-shop-filter]')){
      const selected=chip===button;chip.classList.toggle('is-current',selected);chip.setAttribute('aria-pressed',selected?'true':'false');
    }
    update();
  });
  for(const tile of shop.querySelectorAll('[data-shop-category-jump]'))tile.addEventListener('click',()=>{
    const target=[...shop.querySelectorAll('[data-shop-filter]')].find(button=>button.dataset.shopFilter===tile.dataset.shopCategoryJump);
    target?.click();
  });
  query?.addEventListener('input',update);
  sort?.addEventListener('change',update);
  update();
  const currentImage=document.getElementById('azh-shop-current-image');
  const printView=shop.querySelector('[data-gallery-print-view]');
  const photoView=shop.querySelector('[data-gallery-photo-view]');
  const galleryButtons=shop.querySelectorAll('[data-gallery-src], [data-gallery-print]');
  for(const button of galleryButtons)button.addEventListener('click',()=>{
    const showPrint=button.hasAttribute('data-gallery-print');
    if(printView){
      printView.hidden=!showPrint;
      photoView.hidden=showPrint;
    }
    if(!showPrint&&currentImage){
      currentImage.src=button.dataset.gallerySrc;
      currentImage.alt=button.dataset.galleryAlt;
    }
    for(const other of galleryButtons)other.setAttribute('aria-pressed',String(other===button));
  });
}

initializeShop(document.getElementById('azh-shop'));
document.addEventListener('azh-shop-rendered',()=>initializeShop(document.getElementById('azh-shop')));
