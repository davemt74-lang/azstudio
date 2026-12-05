"use strict";

(() => {
  const $ = id=>document.getElementById(id);
  const root = $("creative-library-manager");
  if (!root) return;
  const isGallery=root.dataset.view==="gallery";
  let busy=false;
  let gallery=null;
  let editingGroup=null;
  let cards=[];
  let editingGreeting=null;
  let sharedId="";
  let greetingPage=1;
  const requestedCard=new URLSearchParams(location.search).get("card");
  function status(message,error=false,region="library-status"){
    $(region).textContent=message;
    $(region).toggleAttribute("data-error",error);
  }
  function setBusy(value) {
    busy=value;
    for(const input of root.querySelectorAll("button,input:not([readonly]),select,textarea")) input.disabled=value;
    if(!isGallery && !value) $("greeting-save").disabled=!cards.some(card=>card.id===$("greeting-card").value);
  }
  function button(label,fn,secondary=false){
    const b=document.createElement("button");b.type="button";b.textContent=label;
    if(secondary)b.className="secondary";b.disabled=busy;b.addEventListener("click",fn);return b;
  }
  function link(label,url){
    const a=document.createElement("a");a.className="library-button secondary";a.href=url;a.textContent=label;
    a.target="_blank";a.rel="noopener";return a;
  }
  function shareField(url){
    const input=document.createElement("input");input.type="url";input.readOnly=true;
    input.value=new URL(url,location.href).href;input.hidden=true;input.setAttribute("aria-label","Share link");return input;
  }
  async function copy(url,field,region) {
    const full=new URL(url,location.href).href;
    try{await navigator.clipboard.writeText(full);status("Link copied.",false,region);}
    catch{field.hidden=false;field.focus();field.select();status("Use your browser’s Copy command to copy the selected link.",false,region);}
  }
  function renderGallery(data,populate=true){
    gallery=data;
    const cover=populate?data.cover:$("gallery-cover").value;
    $("gallery-cover").replaceChildren(new Option("No cover image",""),...data.cards.map(card=>new Option(card.name,card.id)));
    $("gallery-cover").value=data.cards.some(card=>card.id===cover)?cover:"";
    if(populate){
      $("gallery-name").value=data.displayName;
      $("gallery-bio").value=data.bio;
      $("gallery-theme").value=data.theme;
      $("gallery-enabled").checked=data.enabled;
      $("gallery-name").required=data.enabled;
    }
    $("gallery-visibility-note").textContent=data.profileVisibility==="public"?
      "Your profile is public. Visitors with the gallery link can browse without signing in.":
      data.profileVisibility==="members"?"Your profile is members-only. Gallery visitors must sign in.":
      "Your profile is private. Only you and administrators can view this gallery. Change your profile visibility in Account settings to share it more widely.";
    $("gallery-share").hidden=!data.url;
    $("gallery-url").value=data.url?new URL(data.url,location.href).href:"";
    if(data.url)$("gallery-open").href=data.url;
    else $("gallery-open").removeAttribute("href");
    const list=$("gallery-group-list");list.replaceChildren();
    if(!data.collections.length){const p=document.createElement("p");p.textContent="Create collections for holidays, themes or occasions.";list.append(p);}
    for(const group of data.collections){
      const item=document.createElement("article");item.className="library-item";
      const h=document.createElement("h3");h.textContent=group.name;
      const p=document.createElement("p");p.textContent=group.cards.length+(group.cards.length===1?" card":" cards")+(group.description?"\n"+group.description:"");
      const actions=document.createElement("div");actions.className="library-actions";
      actions.append(button("Edit",()=>editGroup(group),true),button("Delete",()=>deleteGroup(group),true));
      item.append(h,p,actions);
      if(group.url){const field=shareField(group.url);actions.append(button("Copy link",()=>copy(group.url,field,"gallery-group-status")),link("View collection",group.url));item.append(field);}
      list.append(item);
    }
  }
  function editGroup(group=null){
    if(busy)return;
    editingGroup=group;
    $("gallery-group-heading").textContent=group?"Edit collection":"New collection";
    $("group-name").value=group?.name||"";$("group-description").value=group?.description||"";
    $("group-card-choices").replaceChildren();
    for(const card of gallery.cards){
      const label=document.createElement("label");const checkbox=document.createElement("input");
      checkbox.type="checkbox";checkbox.value=card.id;checkbox.checked=group?.cards.includes(card.id)||false;
      label.append(checkbox,document.createTextNode(card.name));$("group-card-choices").append(label);
    }
    if(!gallery.cards.length)$("group-card-choices").textContent="Publish a public card to include it in a collection.";
    $("gallery-group-editor").hidden=false;status("",false,"group-edit-status");$("group-name").focus();
  }
  async function deleteGroup(group){
    if(busy||!confirm("Delete this collection? Its published cards stay available."))return;
    setBusy(true);
    try{
      renderGallery(await studioStore.mutate("gallery-group-delete",{id:group.id,revision:group.revision}),false);
      if(editingGroup?.id===group.id)$("gallery-group-editor").hidden=true;
      status("Collection deleted.",false,"gallery-group-status");
    }catch(error){status(error.message,true,"gallery-group-status");}
    finally{setBusy(false);}
  }
  function connectGallery(){
    $("gallery-enabled").addEventListener("change",()=>$("gallery-name").required=$("gallery-enabled").checked);
    $("gallery-settings").addEventListener("submit",async event=>{
      event.preventDefault();if(busy)return;setBusy(true);
      status("Saving gallery…");
      try{
        const result=await studioStore.mutate("gallery-save",{revision:gallery.revision,enabled:$("gallery-enabled").checked,
          displayName:$("gallery-name").value,bio:$("gallery-bio").value,theme:$("gallery-theme").value,cover:$("gallery-cover").value});
        renderGallery(result);status(result.enabled?"Gallery saved.":"Customized gallery turned off.");
      }catch(error){status(error.message,true);}
      finally{setBusy(false);}
    });
    $("gallery-copy").addEventListener("click",()=>copy($("gallery-url").value,$("gallery-url"),"gallery-share-status"));
    $("gallery-new-group").addEventListener("click",()=>editGroup());
    $("group-cancel").addEventListener("click",()=>{$("gallery-group-editor").hidden=true;editingGroup=null;});
    $("gallery-group-form").addEventListener("submit",async event=>{
      event.preventDefault();if(busy)return;setBusy(true);
      try{
        const choices=[...$("group-card-choices").querySelectorAll("input:checked")].map(input=>input.value);
        const result=await studioStore.mutate("gallery-group-save",{id:editingGroup?.id||"",revision:editingGroup?.revision||0,name:$("group-name").value,
          description:$("group-description").value,cards:choices});
        renderGallery(result,false);editingGroup=null;$("gallery-group-editor").hidden=true;
        status("Collection saved.",false,"gallery-group-status");
      }catch(error){status(error.message,true,"group-edit-status");}
      finally{setBusy(false);}
    });
  }
  function cardOptions(selected){
    $("greeting-card").replaceChildren(new Option("Choose a published card",""),...cards.map(card=>new Option(card.name,card.id)));
    if(cards.some(card=>card.id===selected))$("greeting-card").value=selected;
    else if(cards.length===1&&!selected)$("greeting-card").value=cards[0].id;
    $("greeting-no-cards").hidden=cards.length>0;
  }
  function editGreeting(greeting=null,focus=false){
    editingGreeting=greeting;
    $("greeting-heading").textContent=greeting?"Edit digital card":"New digital card";
    $("greeting-save").textContent=greeting?"Save changes":"Create share link";
    $("greeting-cancel").hidden=!greeting;
    cardOptions(greeting?.card||requestedCard);
    $("greeting-recipient").value=greeting?.recipient||"";$("greeting-sender").value=greeting?.sender||"";
    $("greeting-message").value=greeting?.message||"";$("greeting-animation").value=greeting?.animation||"tap";
    $("greeting-save").disabled=busy||!$("greeting-card").value;
    status("",false,"greeting-edit-status");if(focus)$("greeting-card").focus();
  }
  function renderGreetings(data,page){
    greetingPage=page;cards=data.cards;
    const list=$("greeting-list");list.replaceChildren();
    if(!data.greetings.length){const p=document.createElement("p");p.textContent=page>1?"No more greetings.":"No digital card links yet. Create one above.";list.append(p);}
    for(const greeting of data.greetings){
      const item=document.createElement("article");item.className="library-item";
      const name=cards.find(card=>card.id===greeting.card)?.name||"Published card";
      const h=document.createElement("h3");h.textContent=greeting.recipient?"To "+greeting.recipient:name;
      const p=document.createElement("p");p.textContent=(greeting.recipient?name+" · ":"")+(greeting.sender?"From "+greeting.sender+" · ":"")+(greeting.animation==="auto"?"Automatic opening":"Tap to open");
      const actions=document.createElement("div");actions.className="library-actions";
      const field=shareField(greeting.url);
      actions.append(button("Copy link",()=>copy(greeting.url,field,"greeting-list-status")),link("View",greeting.url),button("Edit",()=>editGreeting(greeting,true),true),button("Revoke",()=>revoke(greeting),true));
      const time=document.createElement("time");time.dateTime=greeting.createdAt;time.textContent="Created "+new Date(greeting.createdAt).toLocaleString();
      item.append(h,p,actions,time,field);list.append(item);
    }
    $("greeting-newest").hidden=page===1;$("greeting-older").hidden=!data.hasMore;
  }
  async function loadGreetings(page=1){
    const data=await studioStore.fetch("greetings",{page});
    const selected=$("greeting-card").value;
    renderGreetings(data,page);cardOptions(selected);
  }
  function showShared(greeting){
    sharedId=greeting.id;$("greeting-shared").hidden=false;
    $("greeting-url").value=new URL(greeting.url,location.href).href;
    $("greeting-open").href=greeting.url;status("",false,"greeting-share-status");
  }
  async function refreshGreetingPage(page){
    if(busy)return;setBusy(true);
    try{await loadGreetings(page);status("",false,"greeting-list-status");}
    catch(error){status(error.message,true,"greeting-list-status");}
    finally{setBusy(false);}
  }
  async function revoke(greeting){
    if(busy||!confirm("Revoke this greeting link? Your original published card stays available."))return;
    setBusy(true);
    try{
      await studioStore.mutate("greeting-revoke",{id:greeting.id});
      if(sharedId===greeting.id){
        $("greeting-shared").hidden=true;$("greeting-url").value="";$("greeting-open").removeAttribute("href");sharedId="";
      }
      if(editingGreeting?.id===greeting.id)editGreeting();
      try{await loadGreetings();status("Greeting link revoked.",false,"greeting-list-status");}
      catch{status("Link revoked. Refresh the list to update it.",true,"greeting-list-status");}
    }catch(error){status(error.message,true,"greeting-list-status");}
    finally{setBusy(false);}
  }
  function connectGreetings(){
    $("greeting-card").addEventListener("change",()=>$("greeting-save").disabled=busy||!$("greeting-card").value);
    $("greeting-cancel").addEventListener("click",()=>editGreeting(null,true));
    $("greeting-copy").addEventListener("click",()=>copy($("greeting-url").value,$("greeting-url"),"greeting-share-status"));
    $("greeting-refresh").addEventListener("click",()=>refreshGreetingPage(1));
    $("greeting-newest").addEventListener("click",()=>refreshGreetingPage(1));
    $("greeting-older").addEventListener("click",()=>refreshGreetingPage(greetingPage+1));
    $("greeting-form").addEventListener("submit",async event=>{
      event.preventDefault();if(busy||!$("greeting-card").value)return;setBusy(true);
      status("Saving greeting…",false,"greeting-edit-status");
      try{
        const result=await studioStore.mutate("greeting-save",{id:editingGreeting?.id||"",revision:editingGreeting?.revision||0,
          card:$("greeting-card").value,recipient:$("greeting-recipient").value,sender:$("greeting-sender").value,
          message:$("greeting-message").value,animation:$("greeting-animation").value});
        showShared(result);editGreeting();status("Greeting saved.",false,"greeting-edit-status");
        try{await loadGreetings();status("",false,"greeting-list-status");}
        catch{status("Greeting saved. Refresh the list to update it.",true,"greeting-list-status");}
      }catch(error){status(error.message,true,"greeting-edit-status");}
      finally{setBusy(false);}
    });
  }
  async function load(){
    if(busy)return;setBusy(true);$("library-retry").hidden=true;status("Opening your library…");
    try{
      if(isGallery){
        renderGallery(await studioStore.fetch("gallery"));$("gallery-settings-panel").hidden=$("gallery-groups-panel").hidden=false;
      }else{
        await loadGreetings();editGreeting();$("greeting-editor").hidden=$("greeting-links").hidden=false;
      }
      status("");
    }catch(error){status(error.message,true);$("library-retry").hidden=false;}
    finally{setBusy(false);}
  }
  $("library-retry").addEventListener("click",load);
  if(isGallery)connectGallery();else connectGreetings();
  load();
})();
