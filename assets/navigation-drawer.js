/* Shared modal behavior for the public menu and mobile member sidebar. */
(() => {
 'use strict';
 if(window.azMountNavigationDrawer)return;
 let active=null;
 window.azMountNavigationDrawer=({panel,toggle,query,title,onChange})=>{
   if(!panel||!toggle)return null;
   if(panel.azNavigationDrawer)return panel.azNavigationDrawer;
   const media=window.matchMedia(query), heading=document.createElement('div'), label=document.createElement('strong'), closeButton=document.createElement('button'), backdrop=document.createElement('div');
   heading.className='azh-navigation-drawer-heading';label.textContent=title;closeButton.type='button';closeButton.className='azh-navigation-drawer-close';closeButton.textContent='×';closeButton.setAttribute('aria-label','Close menu');
   heading.append(label,closeButton);panel.prepend(heading);
   backdrop.className='azh-navigation-backdrop';backdrop.hidden=true;backdrop.setAttribute('aria-hidden','true');document.body.append(backdrop);
   panel.dataset.navigationDrawer='true';
   const originalRole=panel.getAttribute('role'),originalTabindex=panel.getAttribute('tabindex');
   let open=false,inertElements=[];
   const focusable=()=>Array.from(panel.querySelectorAll('a[href],button:not([disabled]),summary,input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex="0"]')).filter(el=>el.getClientRects().length&&!el.closest('[inert]'));
   const isolate=()=>{
     let branch=panel;
     while(branch.parentElement){
       for(const sibling of branch.parentElement.children){
         if(sibling===branch||sibling===backdrop||['SCRIPT','LINK','STYLE'].includes(sibling.tagName))continue;
         inertElements.push([sibling,sibling.inert]);sibling.inert=true;
       }
       branch=branch.parentElement;if(branch===document.body)break;
     }
   };
   const sync=()=>{
     panel.dataset.drawerOpen=String(open);
     toggle.setAttribute('aria-expanded',String(media.matches?open:panel.tagName==='ASIDE'));
     onChange?.(open,media.matches);
   };
   const setOpen=(wanted,restoreFocus=true)=>{
     wanted=Boolean(wanted&&media.matches);
     if(wanted===open){sync();return;}
     if(wanted&&active&&active!==controller)active.close(false);
     open=wanted;
     if(open){
       active=controller;backdrop.hidden=false;document.body.classList.add('azh-navigation-open');
       panel.setAttribute('role','dialog');panel.setAttribute('aria-modal','true');panel.setAttribute('tabindex','-1');
       sync();isolate();closeButton.focus();
     }else{
       backdrop.hidden=true;
       for(const [element,wasInert] of inertElements)element.inert=wasInert;
       inertElements=[];
       if(originalRole===null)panel.removeAttribute('role');else panel.setAttribute('role',originalRole);
       panel.removeAttribute('aria-modal');
       if(originalTabindex===null)panel.removeAttribute('tabindex');else panel.setAttribute('tabindex',originalTabindex);
       if(active===controller){active=null;document.body.classList.remove('azh-navigation-open');}
       sync();if(restoreFocus&&toggle.getClientRects().length)toggle.focus();
     }
   };
   const controller={close:(restore=true)=>setOpen(false,restore)};
   panel.azNavigationDrawer=controller;
   toggle.addEventListener('click',()=>setOpen(!open));
   closeButton.addEventListener('click',()=>setOpen(false));backdrop.addEventListener('click',()=>setOpen(false));
   panel.addEventListener('click',event=>{if(event.target.closest('a[href]'))setOpen(false,false);});
   document.addEventListener('keydown',event=>{
     if(!open)return;
     if(event.key==='Escape'){event.preventDefault();setOpen(false);return;}
     if(event.key!=='Tab')return;
     const elements=focusable(),first=elements[0],last=elements[elements.length-1];
     if(!first){event.preventDefault();panel.focus();return;}
     if(event.shiftKey&&(document.activeElement===first||!panel.contains(document.activeElement))){event.preventDefault();last.focus();}
     else if(!event.shiftKey&&(document.activeElement===last||!panel.contains(document.activeElement))){event.preventDefault();first.focus();}
   });
   media.addEventListener('change',()=>{if(!media.matches)setOpen(false,false);sync();});
   sync();return controller;
 };
})();
