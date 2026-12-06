const source=document.getElementById('digital-source');
if(source){
  const version=document.getElementById('digital-source-version');
  const form=source.form;
  const change=()=>{version.value=source.selectedOptions[0]?.dataset.version||'';};
  source.addEventListener('change',change);change();
  form.addEventListener('submit',event=>{if(!version.value){event.preventDefault();source.focus();}});
}
for(const button of document.querySelectorAll('[data-digital-copy]')){
  button.addEventListener('click',async()=>{
    const panel=button.closest('.azh-store-panel');
    const input=panel.querySelector('[data-digital-share]');
    const status=panel.querySelector('[data-digital-copy-status]');
    try{
      await navigator.clipboard.writeText(new URL(input.value,document.baseURI).href);
      status.textContent='Link copied.';
    }catch{
      input.value=new URL(input.value,document.baseURI).href;
      input.focus();input.select();
      status.textContent='Select and copy the link above.';
    }
  });
}
