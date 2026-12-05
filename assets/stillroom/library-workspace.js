"use strict";

/** Account-backed private collections and reusable templates for the editor. */
const creativeLibrary = (() => {
  const selection = {photo:"all", card:"all"};
  const folders = {photo:[], card:[]};
  let nameRequest = null;
  let templatePage = 1;
  const prefix = kind => (kind === "photo" ? "photos" : "cards") + "-collection-";
  const field = (kind, id) => $(prefix(kind) + id);
  const onPage = kind => !$(kind === "photo" ? "saved" : "my-cards").hidden;
  const folderForSave = kind => /^[a-f0-9]{32}$/.test(selection[kind]) ? selection[kind] : "";
  function button(label, handler, ariaLabel = "") {
    const control = document.createElement("button");
    control.className = "button";
    control.type = "button";
    control.textContent = label;
    if (ariaLabel) control.setAttribute("aria-label",ariaLabel);
    control.addEventListener("click", handler);
    return control;
  }
  async function list(kind, page) {
    const selected = selection[kind];
    try {
      return await studioStore.list(kind,page,selected);
    } catch (error) {
      if (error.code === "creative_collection_missing" && selected !== "all") {
        try { return {...await studioStore.list(kind,1,"all"),restart:true}; }
        catch (retry) { error=retry; }
      }
      if (error.code !== "creative_library_pending") throw error;
      const restart=selected!=="all";
      return {...await studioStore.list(kind,restart?1:page),collections:null,selected:"all",restart};
    }
  }
  function apply(kind, result) {
    selection[kind] = result.selected || "all";
    folders[kind] = result.collections || [];
    const filter = field(kind,"filter");
    filter.replaceChildren(new Option(kind === "photo" ? "All photos" : "All cards","all"),
      new Option("Unfiled","unfiled"),...folders[kind].map(folder=>new Option(folder.name,folder.id)));
    filter.value = selection[kind];
    filter.disabled = field(kind,"new").disabled = !result.collections;
    const active = folders[kind].find(folder=>folder.id===filter.value);
    field(kind,"rename").hidden = field(kind,"delete").hidden = !active;
    const status = field(kind,"status");
    status.textContent = !result.collections ? "Collections are temporarily unavailable. Your saved projects are unchanged." :
      active ? "New saves go to " + active.name + "." : "";
    status.hidden = !status.textContent;
  }
  function attachMove(tile, kind, item) {
    if (!folders[kind].length) return;
    const label = document.createElement("label");
    label.className = "library-collection-move";
    label.textContent = "Collection";
    const select = document.createElement("select");
    select.setAttribute("aria-label","Move " + item.name + " to collection");
    select.replaceChildren(new Option("Unfiled",""),...folders[kind].map(folder=>new Option(folder.name,folder.id)));
    select.value = item.collectionId || "";
    select.addEventListener("change",async()=>{
      select.disabled = true;
      try {
        await studioStore.mutate("collection-move",{kind,projectId:item.id,collectionId:select.value,previousCollectionId:item.collectionId||""});
        notify("Collection updated");
      } catch(error) { notify(error.message,true); }
      if(onPage(kind)) route();
    });
    label.append(select);
    tile.append(label);
  }
  function naming(title, initial, confirmLabel, action, completed) {
    if(nameRequest) return;
    nameRequest = {action,completed,busy:false};
    $("library-name-title").textContent = title;
    $("library-name").value = initial;
    $("library-name-save").textContent = confirmLabel;
    $("library-name-error").hidden = true;
    $("library-name-dialog").showModal();
    $("library-name").select();
  }
  function nameCollection(kind, folder = null) {
    naming(folder ? "Rename collection":"New collection",folder?.name||"",folder?"Rename":"Create",
      name=>studioStore.mutate("collection-save",{kind,name,id:folder?.id||"",revision:folder?.revision||0}),
      saved=>{selection[kind]=saved.id;if(onPage(kind))route();notify(folder?"Collection renamed":"Collection created");});
  }
  async function deleteCollection(kind,folder) {
    if(!folder || !confirm("Delete “"+folder.name+"”? Its items will move to Unfiled.")) return;
    try {
      await studioStore.mutate("collection-delete",{kind,id:folder.id,revision:folder.revision});
      if(selection[kind]===folder.id)selection[kind]="all";
      if(onPage(kind))route();
      notify("Collection deleted");
    } catch(error){notify(error.message,true);if(onPage(kind))route();}
  }
  function saveTemplate(card) {
    const id = studioStore.id();
    naming("Save as template",card.name,"Save template",
      name=>studioStore.mutate("template-save",{id,name,sourceId:card.id,sourceRevision:card.revision}),
      ()=>notify("Template saved"));
  }
  function attachTemplate(actions,card) {
    actions.append(button("Save as template",()=>saveTemplate(card),"Save "+card.name+" as template"));
  }
  function templateTile(template) {
    const tile=document.createElement("article");
    tile.className="gallery-card";
    const pic=document.createElement("button");
    pic.className="gallery-photo my-card-preview";
    pic.setAttribute("aria-label","Use template "+template.name);
    const img=document.createElement("img");
    img.alt="";img.loading="lazy";img.src=template.previewUrl;
    pic.append(img);
    const open=async()=>{
      if(pic.disabled)return;
      pic.disabled=true;
      try {
        const design=await studioStore.read(template.id);
        if(design.kind!=="template")throw Error("This template is unavailable.");
        if(!$("card-templates").hidden) openEditableCard(design,true);
      } catch(error){notify(error.message,true);}
      finally {pic.disabled=false;}
    };
    pic.addEventListener("click",open);
    const bottom=document.createElement("div");bottom.className="card-bottom";
    const text=document.createElement("div");text.className="card-text";
    const heading=document.createElement("h2");heading.textContent=template.name;
    const size=document.createElement("p");size.textContent=localCardSize(template.printSize);
    text.append(heading,size);
    const actions=document.createElement("div");actions.className="my-card-actions";
    actions.append(button("Use template",open,"Create card from "+template.name),
      button("Rename",()=>naming("Rename template",template.name,"Rename",
        name=>studioStore.mutate("template-rename",{id:template.id,revision:template.revision,name}),
        ()=>{if(!$("card-templates").hidden)loadTemplates();notify("Template renamed");}),"Rename "+template.name),
      button("Delete",async()=>{
        if(!confirm("Delete this template? Cards created from it are not affected."))return;
        try {await studioStore.mutate("delete",{id:template.id,revision:template.revision});
          if(!$("card-templates").hidden)loadTemplates();notify("Template deleted");}
        catch(error){notify(error.message,true);}
      },"Delete "+template.name));
    bottom.append(text,actions);tile.append(pic,bottom);return tile;
  }
  async function loadTemplates(page=1) {
    const run=++cardLibraryRun;
    const count=$("template-count");count.textContent="Loading templates…";$("templates-more").hidden=true;
    try {
      const data=await studioStore.list("template",page);
      if(run!==cardLibraryRun||$("card-templates").hidden)return;
      templatePage=page;
      const list=$("template-list");
      if(page===1)list.replaceChildren();
      list.append(...data.items.map(templateTile));
      const total=list.childElementCount;
      count.textContent=total+(total===1?" template":" templates");
      $("templates-more").hidden=!data.hasMore;
      if(!total) {
        const empty=document.createElement("div");empty.className="gallery-empty";
        const heading=document.createElement("h2");heading.textContent="No templates yet";
        const detail=document.createElement("p");detail.textContent="Choose Save as template on any saved card.";
        empty.append(heading,detail);list.append(empty);
      }
    } catch(error){if(run===cardLibraryRun)count.textContent=error.message;}
  }
  function connect() {
    for(const kind of ["photo","card"]) {
      const active=()=>folders[kind].find(folder=>folder.id===selection[kind]);
      field(kind,"filter").addEventListener("change",event=>{selection[kind]=event.target.value;route();});
      field(kind,"new").addEventListener("click",()=>nameCollection(kind));
      field(kind,"rename").addEventListener("click",()=>{if(active())nameCollection(kind,active());});
      field(kind,"delete").addEventListener("click",()=>deleteCollection(kind,active()));
    }
    $("templates-more").addEventListener("click",()=>loadTemplates(templatePage+1));
    $("library-name-cancel").addEventListener("click",()=>$("library-name-dialog").close());
    $("library-name-dialog").addEventListener("cancel",event=>{if(nameRequest?.busy)event.preventDefault();});
    $("library-name-dialog").addEventListener("close",()=>{nameRequest=null;});
    $("library-name-form").addEventListener("submit",async event=>{
      event.preventDefault();
      const pending=nameRequest;
      if(!pending||pending.busy)return;
      const name=$("library-name").value.trim();
      if(!name)return;
      pending.busy=true;$("library-name-save").disabled=$("library-name-cancel").disabled=true;
      $("library-name-error").hidden=true;
      try {
        const result=await pending.action(name);
        $("library-name-dialog").close();
        pending.completed(result);
      } catch(error){$("library-name-error").textContent=error.message;$("library-name-error").hidden=false;}
      finally {pending.busy=false;$("library-name-save").disabled=$("library-name-cancel").disabled=false;}
    });
  }
  function digitalLink(card) {
    return card?.kind==="card" && card.publication && !card.publication.clubPostId && /^[a-f0-9]{32}$/.test(card.id)
      ? "creative-library.php?view=digital&card="+card.id : null;
  }
  function attachDigital(actions,card) {
    const href=digitalLink(card);
    if(!href)return;
    const link=document.createElement("a");
    link.className="button";link.href=href;link.target="_top";link.textContent="Digital card";
    link.setAttribute("aria-label","Personalize digital card for "+card.name);
    actions.append(link);
  }
  return {list,apply,attachMove,folderForSave,attachTemplate,loadTemplates,connect,digitalLink,attachDigital,resetSelection:kind=>{selection[kind]="all";}};
})();
