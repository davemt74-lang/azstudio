const editor=document.querySelector('[data-badge-editor]');
if(editor){
  const types=JSON.parse(editor.dataset.badgeLabels),rows=Array.from(editor.querySelectorAll('[data-badge-row]'));
  const preview=editor.querySelector('[data-badge-preview]'),add=editor.querySelector('[data-badge-add]');
  const value=(root,suffix)=>root.querySelector(`[name$="[${suffix}]"]`)?.value||'';
  function render(){
    preview.querySelector('[data-product-badges]')?.remove();
    const group=document.createElement('div');group.className='azh-product-badges azh-product-badges--'+value(editor,'size');group.dataset.productBadges='';group.dataset.position=value(editor,'position');group.setAttribute('aria-label','Product badges');
    const badge=(label,shape,color,type)=>{const item=document.createElement('span');item.className=`azh-product-badge azh-product-badge--${shape} azh-product-badge--${color}${Array.from(label).length>18?' azh-product-badge--long':''}`;item.textContent=label;item.dataset.productBadge=type;group.append(item);};
    for(const row of rows){
      const type=value(row,'type'),text=row.querySelector('input');
      row.hidden=type==='none';text.disabled=type!=='custom';text.required=type==='custom';
      if(type!=='none')badge(type==='custom'?(text.value||'Your label'):types[type],value(row,'shape'),value(row,'color'),type);
    }
    const mode=value(editor,'saleMode');
    if(mode!=='hidden')badge(mode==='sale'?'On Sale':'Save 20%',value(editor,'saleShape'),value(editor,'saleColor'),'automatic-sale');
    if(group.childElementCount)preview.append(group);
    add.disabled=rows.every(row=>value(row,'type')!=='none');
  }
  for(const row of rows)row.querySelector('[data-badge-remove]').addEventListener('click',()=>{row.querySelector('select').value='none';row.querySelector('input').value='';render();add.focus();});
  add.addEventListener('click',()=>{const row=rows.find(row=>value(row,'type')==='none');if(!row)return;row.querySelector('select').value='custom';render();row.querySelector('input').focus();});
  editor.addEventListener('input',render);editor.addEventListener('change',render);render();
}
