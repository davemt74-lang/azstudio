#!/usr/bin/env python3
"""Real PHP/SQLite and Chromium journeys for account-backed creative library features."""
import importlib.util
import json
from pathlib import Path
import re
import subprocess
from urllib.parse import urljoin
from playwright.sync_api import expect

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location("creative_fixture",ROOT/"tests/creative-studio-browser.py")
fixture=importlib.util.module_from_spec(spec);spec.loader.exec_module(fixture)
store=fixture.store


def create_collection(workspace, kind, name):
    workspace.locator("#"+kind+"-collection-new").click()
    expect(workspace.locator("#library-name-dialog")).to_be_visible()
    workspace.locator("#library-name").fill(name)
    workspace.locator("#library-name-save").click()
    expect(workspace.locator("#library-name-dialog")).to_be_hidden()
    expect(workspace.locator("#"+kind+"-collection-filter option:checked")).to_have_text(name)


def choose_collection(workspace, kind, name):
    field=workspace.locator("#"+kind+"-collection-filter")
    field.select_option(label=name)
    expect(field.locator("option:checked")).to_have_text(name)


def upload_photo(page, workspace, basename, name):
    with page.expect_file_chooser() as chooser:
        workspace.locator("#gallery-upload").click()
    chooser.value.set_files(str(ROOT/"assets"/basename))
    expect(workspace.locator("#save")).to_be_enabled()
    workspace.locator("#photo-name").fill(name)
    workspace.locator("#save").click()
    expect(workspace.locator("#toast-text")).to_contain_text("Saved to Saved Photos")
    workspace.locator("#saved-link").click()
    expect(workspace.get_by_role("heading",name=name,exact=True)).to_be_visible()


def save_card(workspace,name):
    workspace.locator("#save-card").click()
    workspace.locator("#card-name").fill(name)
    workspace.locator("#confirm-save-card").click()
    expect(workspace.locator("#toast-text")).to_contain_text("Card saved")
    workspace.locator("#my-cards-link").click()
    expect(workspace.get_by_role("heading",name=name,exact=True)).to_be_visible()


def check_migration_fallback(actor,base,app):
    """A denied first-use migration must not lock an existing creator out of the studio."""
    seeded=fixture.php_fixture(app,"""
    $bytes=file_get_contents(AZ_ROOT.'/assets/shop-demo-bottle-v157.webp');
    $a=az_creative_begin_upload(['checksum'=>hash('sha256',$bytes),'mime'=>'image/webp','size'=>strlen($bytes)],101);
    $p=tempnam(sys_get_temp_dir(),'creative-fixture-');file_put_contents($p,$bytes);
    az_creative_upload_chunk($a['id'],0,$p,101);unlink($p);
    $m=['$asset'=>$a['id']];$photo=az_id();$card=az_id();
    az_creative_save(['id'=>$photo,'kind'=>'photo','name'=>'Recovery photo','revision'=>0,
        'data'=>['image'=>$m,'preview'=>$m,'width'=>100,'height'=>100,'layers'=>[['image'=>$m]]]],101);
    az_creative_save(['id'=>$card,'kind'=>'card','revision'=>0,'name'=>'Recovery card',
        'data'=>['design'=>['version'=>1,'size'=>'5x7','panels'=>[]],
            'faces'=>array_fill_keys(['front','left','right','back'],$m)]],101);
    echo json_encode([$photo,$card]);
    """)
    lock=app/"storage/schema-migration.lock"
    backup=lock.with_name("schema-migration.library-fixture")
    if lock.exists():lock.rename(backup)
    lock.mkdir()
    recovery=actor.new_page()
    try:
        recovery.goto(base+"creative-studio.php?tool=cards")
        work=recovery.frame_locator("main iframe")
        expect(work.get_by_role("heading",name="Recovery card",exact=True)).to_be_visible()
        expect(work.locator("#cards-collection-status")).to_contain_text("temporarily unavailable")
        expect(work.locator("#cards-collection-new")).to_be_disabled()
        work.locator("#saved-link").click()
        expect(work.get_by_role("heading",name="Recovery photo",exact=True)).to_be_visible()
        expect(work.locator("#photos-collection-status")).to_contain_text("temporarily unavailable")
    finally:
        lock.rmdir()
        if backup.exists():backup.rename(lock)
    recovery.reload()
    work=recovery.frame_locator("main iframe")
    work.locator("#saved-link").click()
    expect(work.locator("#photos-collection-new")).to_be_enabled()
    expect(work.get_by_role("heading",name="Recovery photo",exact=True)).to_be_visible()
    recovery.close()
    fixture.php_fixture(app,"foreach(array_slice($argv,1) as $id) az_creative_remove_publication($id,101,1,true);",*seeded)
    print("Library migration failure preserves existing projects; the next request repairs the library: PASS",base,flush=True)


def check(browser,base,app,ids):
    club=fixture.php_fixture(app,"""
    az_social_save(['revision'=>0,'visibility'=>'public','handle'=>'library-creator'],101);
    $draft=az_creator_club_save_post(az_account_user(101),['title'=>'Private greeting','audience'=>'followers'],false);
    echo json_encode($draft['id']);
    """)
    movie=app/"storage"/"library-fixture.mp4"
    subprocess.run(["ffmpeg","-loglevel","error","-y","-f","lavfi","-i","color=size=128x72:rate=10",
                    "-t","0.5","-an","-c:v","libx264","-pix_fmt","yuv420p",str(movie)],check=True)
    creator=store.actor(browser,base,101);other_device=store.actor(browser,base,101)
    other=store.actor(browser,base,100);customer=store.actor(browser,base,102);guest=browser.new_context()
    creator.grant_permissions(["clipboard-read","clipboard-write"])
    check_migration_fallback(creator,base,app)
    errors=[]
    page=creator.new_page();page.on("pageerror",lambda error:errors.append(str(error)))
    page.goto(base+"creative-studio.php?tool=cards")
    workspace=page.frame_locator("main iframe")
    expect(workspace.locator("#my-cards-count")).to_have_text("0 cards")
    workspace.locator("#saved-link").click()
    expect(workspace.locator("#gallery-count")).to_have_text("0 photos")
    create_collection(workspace,"photos","Portraits")
    expect(workspace.get_by_role("heading",name="No photos in this collection")).to_be_visible()
    upload_photo(page,workspace,"shop-demo-bottle-v157.webp","Library portrait")
    expect(workspace.locator("#gallery-count")).to_have_text("1 photo")
    expect(workspace.get_by_label("Move Library portrait to collection").locator("option:checked")).to_have_text("Portraits")
    upload_photo(page,workspace,"shop-demo-lounge-v157.webp","Second portrait")
    expect(workspace.locator("#gallery-count")).to_have_text("2 photos")
    create_collection(workspace,"photos","Travel")
    workspace.locator("#photos-collection-new").click()
    workspace.locator("#library-name").fill("travel")
    workspace.locator("#library-name-save").click()
    expect(workspace.locator("#library-name-error")).to_contain_text("already exists")
    workspace.locator("#library-name-cancel").click()
    choose_collection(workspace,"photos","All photos")
    move=workspace.get_by_label("Move Library portrait to collection")
    move.select_option(label="Travel")
    expect(workspace.locator("#toast-text")).to_have_text("Collection updated")
    choose_collection(workspace,"photos","Travel")
    expect(workspace.locator("#gallery-count")).to_have_text("1 photo")
    device=other_device.new_page()
    device.goto(base+"creative-studio.php")
    device_ui=device.frame_locator("main iframe")
    device_ui.locator("#saved-link").click()
    choose_collection(device_ui,"photos","Travel")
    expect(device_ui.get_by_role("heading",name="Library portrait")).to_be_visible()
    device_ui.locator("#photos-collection-rename").click()
    device_ui.locator("#library-name").fill("Trips")
    device_ui.locator("#library-name-save").click()
    expect(device_ui.locator("#photos-collection-filter option:checked")).to_have_text("Trips")
    device.once("dialog",lambda dialog:dialog.accept())
    device_ui.locator("#photos-collection-delete").click()
    choose_collection(device_ui,"photos","Unfiled")
    expect(device_ui.locator("#photos-collection-filter option").filter(has_text="Trips")).to_have_count(0)
    expect(device_ui.locator("#photos-collection-filter option:checked")).to_have_text("Unfiled")
    expect(device_ui.locator("#gallery-count")).to_have_text("1 photo")
    expect(device_ui.get_by_role("heading",name="Library portrait")).to_be_visible()
    print("Photo collections, automatic filing, cross-device persistence, rename, deletion and latest filter selection: PASS",base,flush=True)

    workspace.locator("#my-cards-link").click()
    expect(workspace.locator("#my-cards-count")).to_have_text("0 cards")
    create_collection(workspace,"cards","Holidays")
    workspace.get_by_role("button",name="New card",exact=True).click()
    builder=workspace.frame_locator("#card-maker-frame")
    expect(builder.locator("#panel-plugin")).to_be_visible()
    builder.locator("#panel-plugin").select_option("collage")
    fixture.add_account_photos(workspace,builder.locator("#collage-photos [data-studio-photo]"),["Library portrait","Second portrait"],True)
    expect(builder.locator("#collage-tile option")).to_have_count(2)
    builder.locator("#edit-collage").click()
    builder.locator("#canvas-video").click()
    with page.expect_file_chooser() as chooser:
        builder.locator("#pick-tile-video").click()
    chooser.value.set_files(str(movie))
    expect(builder.locator("#tile-video-file")).to_have_text(movie.name)
    builder.locator("#tile-video-form").get_by_role("button",name="Apply",exact=True).click()
    expect(builder.locator("#tile-video-dialog")).to_be_hidden()
    builder.locator("#edit-collage").click()
    builder.locator("#panel-text").fill("Original greeting text")
    save_card(workspace,"Library original")
    expect(workspace.get_by_label("Move Library original to collection").locator("option:checked")).to_have_text("Holidays")
    original=store.sql(app,"SELECT id,name,payload,revision FROM creative_projects WHERE kind='card' AND owner_id=101")[0]
    original_id=original["id"]
    clip=json.loads(original["payload"])["media"]["clips"][0]["id"]
    workspace.get_by_role("button",name="Save Library original as template").click()
    workspace.locator("#library-name").fill("Reusable greeting")
    workspace.locator("#library-name-save").click()
    expect(workspace.locator("#toast-text")).to_have_text("Template saved")
    workspace.get_by_role("link",name="Templates",exact=True).click()
    expect(workspace.get_by_role("heading",name="Reusable greeting")).to_be_visible()
    original_template=store.sql(app,"SELECT id,name,payload,revision FROM creative_projects WHERE kind='template' AND owner_id=101")[0]
    assert original_template["payload"]==original["payload"]
    assert other.request.get(base+"creative-studio-api.php?action=project&id="+original_template["id"]).status==404
    # Templates are editable copies, not publications, and can be reused from another session.
    device.goto(base+"creative-studio.php?tool=cards")
    device_ui=device.frame_locator("main iframe")
    device_ui.get_by_role("link",name="Templates",exact=True).click()
    device_ui.get_by_role("button",name="Rename Reusable greeting",exact=True).click()
    device_ui.locator("#library-name").fill("Celebration template")
    device_ui.locator("#library-name-save").click()
    expect(device_ui.get_by_role("heading",name="Celebration template")).to_be_visible()
    device_ui.get_by_role("button",name="Create card from Celebration template",exact=True).click()
    device_builder=device_ui.frame_locator("#card-maker-frame")
    expect(device_builder.locator("#panel-text")).to_have_value("Original greeting text")
    expect(device_builder.locator("#collage-tile option")).to_have_count(2)
    device_builder.locator("#panel-text").fill("Personalized editable copy")
    device_builder.locator("#panel-plugin").select_option("single")
    fixture.add_account_photos(device_ui,device_builder.locator("#single-upload [data-studio-photo]"),["Second portrait"],False)
    expect(device_builder.locator("#photo-file-name")).to_have_text("Second portrait.png")
    save_card(device_ui,"Editable template copy")
    assert store.sql(app,"SELECT id,name,payload,revision FROM creative_projects WHERE id=?",(original_id,))==[original]
    assert store.sql(app,"SELECT payload FROM creative_projects WHERE id=?",(original_template["id"],))[0]["payload"]==original_template["payload"]
    copy_id=store.sql(app,"SELECT id FROM creative_projects WHERE name='Editable template copy'")[0]["id"]
    device_ui.get_by_role("link",name="Templates",exact=True).click()
    device.once("dialog",lambda dialog:dialog.accept())
    device_ui.get_by_role("button",name="Delete Celebration template",exact=True).click()
    expect(device_ui.get_by_role("heading",name="No templates yet")).to_be_visible()
    device_ui.get_by_role("link",name="My Cards",exact=True).last.click()
    expect(device_ui.get_by_role("heading",name="Editable template copy")).to_be_visible()
    # Narrow workspace navigation, a long collection title and the added card actions.
    create_collection(device_ui,"cards","A long descriptive collection for mobile cards")
    choose_collection(device_ui,"cards","All cards")
    for width in (390,320):
        device.set_viewport_size({"width":width,"height":844})
        expect(device_ui.get_by_role("heading",name="Editable template copy")).to_be_visible()
        assert device_ui.locator("body").evaluate("body=>document.documentElement.scrollWidth<=innerWidth+2")
        device_ui.locator("#saved-link").click()
        expect(device_ui.get_by_role("heading",name="Second portrait",exact=True)).to_be_visible()
        assert device_ui.locator("body").evaluate("body=>document.documentElement.scrollWidth<=innerWidth+2")
        device_ui.locator("#my-cards-link").click()
    device.set_viewport_size({"width":1440,"height":1000})
    print("Editable reusable templates, asset retention, original independence, rename/delete and second device: PASS",base,flush=True)

    page.reload()
    workspace=page.frame_locator("main iframe")
    workspace.locator("#my-cards-link").click()
    choose_collection(workspace,"cards","All cards")
    fixture.publish(workspace,"Library original",protect=True)
    expect(workspace.get_by_role("link",name="Personalize digital card for Library original")).to_be_visible()
    expect(workspace.get_by_role("link",name="Personalize digital card for Editable template copy")).to_have_count(0)
    workspace.get_by_role("link",name="View profile for Library original").click()
    expect(workspace.locator("#profile-gallery")).to_be_visible()
    expect(workspace.locator("#profile-digital")).to_have_attribute("href","creative-library.php?view=digital&card="+original_id)
    workspace.locator("#profile-gallery").click()
    expect(page).to_have_url(base+"creative-library.php?view=gallery")
    expect(page.locator("#gallery-settings-panel")).to_be_visible()
    assert guest.request.get(base+"card-gallery.php?user=101").status==404
    page.locator("#gallery-name").fill("Studio greetings")
    page.locator("#gallery-bio").fill("Original designs and seasonal cards")
    page.locator("#gallery-theme").select_option("teal")
    page.locator("#gallery-cover").select_option(original_id)
    page.locator("#gallery-enabled").check()
    page.locator("#gallery-save").click()
    expect(page.locator("#gallery-share")).to_be_visible()
    gallery_url=page.locator("#gallery-url").input_value()
    assert gallery_url==base+"card-gallery.php?user=101"
    page.locator("#gallery-new-group").click()
    page.locator("#group-name").fill("Holidays")
    page.locator("#group-description").fill("Seasonal greetings")
    page.locator("#group-card-choices").get_by_label("Library original",exact=True).check()
    assert page.locator("#group-card-choices").get_by_label("Editable template copy",exact=True).count()==0
    page.locator("#group-save").click()
    expect(page.locator("#gallery-group-editor")).to_be_hidden()
    expect(page.get_by_role("heading",name="Holidays",exact=True)).to_be_visible()
    group_url=urljoin(base,page.get_by_role("link",name="View collection").get_attribute("href"))
    public=guest.new_page();public.on("pageerror",lambda error:errors.append(str(error)))
    public.goto(gallery_url)
    expect(public.get_by_role("heading",name="Studio greetings")).to_be_visible()
    expect(public.locator(".gallery-cover")).to_be_visible()
    public.locator(".gallery-cover").evaluate("(img)=>img.decode()")
    expect(public.locator(".gallery-card-link")).to_have_count(1)
    expect(public.locator(".azh-public-gallery")).to_have_attribute("style",re.compile("#16665c"))
    public.goto(group_url)
    expect(public.get_by_role("heading",name="Holidays",exact=True)).to_be_visible()
    expect(public.locator(".gallery-card-link")).to_have_count(1)
    page.locator("#gallery-group-list").get_by_role("button",name="Edit",exact=True).click()
    page.locator("#group-name").fill("Celebrations")
    page.locator("#group-save").click()
    expect(page.get_by_role("heading",name="Celebrations",exact=True)).to_be_visible()
    public.reload()
    expect(public.get_by_role("heading",name="Celebrations",exact=True)).to_be_visible()
    for width in (390,320):
        public.set_viewport_size({"width":width,"height":844})
        assert public.evaluate("document.documentElement.scrollWidth <= innerWidth + 2")
        page.set_viewport_size({"width":width,"height":844})
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 2")
    page.set_viewport_size({"width":1280,"height":900})
    profile=guest.new_page();profile.goto(base+"user.php?id=101")
    expect(profile.get_by_role("link",name="View all cards")).to_have_attribute("href","/"+(base.split("/")[-2]+"/" if base.endswith("/studio/") else "")+"card-gallery.php?user=101")
    print("Native gallery appearance, collection share links, profile entry, guest browsing and narrow layouts: PASS",base,flush=True)

    page.goto(base+"creative-library.php?view=digital&card="+original_id)
    expect(page.locator("#greeting-editor")).to_be_visible()
    expect(page.locator("#greeting-card")).to_have_value(original_id)
    assert page.locator("#greeting-card option").count()==2
    page.locator("#greeting-recipient").fill("Sam and family")
    page.locator("#greeting-sender").fill("Taylor")
    page.locator("#greeting-message").fill("Happy birthday!\nEnjoy your message.")
    page.locator("#greeting-save").click()
    expect(page.locator("#greeting-shared")).to_be_visible()
    share=page.locator("#greeting-url").input_value()
    assert share.startswith(base+"digital-card.php?id=")
    expect(page.get_by_role("heading",name="To Sam and family")).to_be_visible()
    page.locator("#greeting-copy").click()
    expect(page.locator("#greeting-share-status")).to_contain_text(re.compile("Link copied|Copy command"))
    assert guest.request.get(base+"creative-studio-api.php?action=greetings").status==401
    assert customer.request.get(base+"creative-studio-api.php?action=greetings").status==403
    assert other.request.get(base+"creative-studio-api.php?action=greetings").json()["data"]["greetings"]==[]
    public.goto(share)
    expect(public.locator("#greeting-title")).to_have_text("A card for Sam and family")
    expect(public.locator("#greeting-sender")).to_have_text("From Taylor")
    expect(public.locator("#digital-message")).to_be_hidden()
    expect(public.locator("#greeting-open")).to_have_text("Open card")
    public.locator("#greeting-open").click()
    expect(public.locator("#profile-book")).to_have_class(re.compile(r"\bopen\b"))
    expect(public.locator("#greeting-message")).to_have_text("Happy birthday!\nEnjoy your message.")
    expect(public.locator("#digital-message")).to_be_visible()
    public.locator("#profile-flat").click()
    expect(public.locator("#profile-flat-images .profile-face")).to_have_count(2)
    public.locator('[data-view="front"]').click()
    expect(public.locator("#profile-flat-images .profile-face")).to_have_count(1)
    face_url=public.locator("#profile-flat-images img").get_attribute("src")
    stream=urljoin(base,"creative-media.php?greeting="+share.split("=")[-1]+"&clip="+clip)
    assert guest.request.get(stream).status==404
    public.locator("#profile-flat-images .profile-hotspot").first.click()
    expect(public.locator("#profile-video-password-form")).to_be_visible()
    public.locator("#profile-video-password").fill("wrong password")
    public.get_by_role("button",name="Unlock video",exact=True).click()
    expect(public.locator("#profile-video-status")).to_contain_text("correct video password")
    public.locator("#profile-video-password").fill("fixture-unlock-123")
    public.get_by_role("button",name="Unlock video",exact=True).click()
    expect(public.locator("#profile-video-player video")).to_be_visible()
    assert guest.request.get(stream,headers={"Range":"bytes=0-15"}).status==206
    public.locator("#close-profile-video").click()
    expect(public.locator("#profile-video-player video")).to_have_count(0)
    page.locator("#greeting-list").get_by_role("button",name="Edit",exact=True).click()
    page.locator("#greeting-recipient").fill("Celebration guest")
    page.locator("#greeting-animation").select_option("auto")
    page.locator("#greeting-message").fill("Updated greeting")
    page.locator("#greeting-save").click()
    expect(page.get_by_role("heading",name="To Celebration guest")).to_be_visible()
    expect(page.locator("#greeting-url")).to_have_value(share)
    public.reload()
    expect(public.locator("#profile-book")).to_have_class(re.compile(r"\bopen\b"))
    expect(public.locator("#greeting-message")).to_have_text("Updated greeting")
    public.emulate_media(reduced_motion="reduce")
    public.reload()
    expect(public.locator("#digital-message")).to_be_visible()
    for width in (390,320):
        public.set_viewport_size({"width":width,"height":844})
        assert public.evaluate("document.documentElement.scrollWidth <= innerWidth + 2")
        page.set_viewport_size({"width":width,"height":844})
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 2")
    page.once("dialog",lambda dialog:dialog.accept())
    page.locator("#greeting-list").get_by_role("button",name="Revoke",exact=True).click()
    expect(page.locator("#greeting-shared")).to_be_hidden()
    expect(page.locator("#greeting-list")).to_contain_text("No digital card links")
    assert guest.request.get(share).status==404
    assert guest.request.get(urljoin(base,face_url)).status==404 and guest.request.get(stream).status==404
    assert guest.request.get(base+"creator-card.php?id="+original_id).status==200
    assert guest.request.get(base+"creator-card.php?id="+copy_id).status==404
    print("Personalized unlisted greetings, 3D and flat opening, video lock, animation, mobile, edit and revocation: PASS",base,flush=True)

    # Converting a published design to a Club attachment never leaves a public greeting.
    page.set_viewport_size({"width":1280,"height":900})
    page.locator("#greeting-card").select_option(original_id)
    page.locator("#greeting-recipient").fill("Private follow-up")
    page.locator("#greeting-save").click()
    expect(page.locator("#greeting-shared")).to_be_visible()
    club_share=page.locator("#greeting-url").input_value()
    page.goto(base+"creative-studio.php?tool=cards")
    workspace=page.frame_locator("main iframe")
    workspace.get_by_role("button",name="Republish Library original",exact=True).click()
    dlg=workspace.locator("#studio-publish-dialog")
    expect(dlg).to_be_visible()
    dlg.locator("#studio-publish-post").select_option(club)
    dlg.locator("#studio-publish-confirm").click()
    expect(dlg).to_be_hidden()
    expect(workspace.get_by_role("link",name="Personalize digital card for Library original")).to_have_count(0)
    assert guest.request.get(club_share).status==404
    assert guest.request.get(base+"creator-card.php?id="+original_id).status==404
    public.goto(gallery_url)
    expect(public.locator(".gallery-card-link")).to_have_count(0)
    assert not errors,errors
    print("Club conversion removes public gallery membership and greeting access; source publishing remains native: PASS",base,flush=True)
    for context in (creator,other_device,other,customer,guest):context.close()


if __name__=="__main__":
    store.check=check
    store.run(include_nested=True)
