const form=document.getElementById('variant-editor');
if(form){
  const hex=form.elements.colorHex,picker=form.querySelector('[data-swatch-picker]');
  picker.addEventListener('input',()=>{hex.value=picker.value;});
  hex.addEventListener('input',()=>{if(/^#[a-f\d]{6}$/i.test(hex.value))picker.value=hex.value;});
  form.querySelector('[data-swatch-clear]').addEventListener('click',()=>{hex.value='';hex.focus();});
}
