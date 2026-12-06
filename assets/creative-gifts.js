const zone=Intl.DateTimeFormat().resolvedOptions().timeZone;
for(const select of document.querySelectorAll('[data-gift-browser-zone]')){
  if(zone&&Array.from(select.options).some(option=>option.value===zone))select.value=zone;
}
for(const form of document.querySelectorAll('[data-gift-form]')){
  const schedule=form.querySelector('[data-gift-schedule]');
  const field=form.elements.localTime;
  const sync=()=>{
    const selected=form.elements.when.value==='schedule';
    schedule.hidden=!selected;field.required=selected;
  };
  form.addEventListener('change',sync);sync();
}
