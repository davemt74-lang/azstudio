<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';

if (is_file(AZ_CONFIG_FILE)) throw new RuntimeException('Use a disposable Creative Studio test checkout.');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');
$GLOBALS['az_database']=$db;
$GLOBALS['az_config_cache']=['app_secret'=>str_repeat('library-fixture-',6)];
$_SESSION=[];
az_create_schema($db);
$checks=0;
function lib_ok(bool $condition,string $message):void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
function lib_denied(callable $fn,int $status):void {
    try {$fn();}
    catch(AzHttpError $error){lib_ok($error->status===$status,'Expected '.$status.', got '.$error->status.': '.$error->getMessage());return;}
    throw new RuntimeException('Expected rejection '.$status);
}
foreach([1=>'admin',2=>'model',3=>'model',4=>'fan'] as $id=>$role){
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')
        ->execute([$id,'Library '.$id,'library-'.$id.'@example.invalid','fixture-unused-hash',az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id,$role]);
}
$author=az_account_user(2);$other=az_account_user(3);$fan=az_account_user(4);
az_social_save(['revision'=>0,'visibility'=>'public','handle'=>'gallery-fixture'],2);
function lib_asset(int $owner):string {
    $id=az_id();az_db()->prepare("INSERT INTO creative_assets(id,owner_id,checksum,mime,byte_count,received,ready,updated_at)
        VALUES(?,?,?,'image/webp',4,4,1,?)")->execute([$id,$owner,hash('sha256',$id),az_now()]);return $id;
}
$asset=lib_asset(2);$otherAsset=lib_asset(3);
$marker=['$asset'=>$asset];$clip=az_id();
$cardData=['design'=>['version'=>1,'size'=>'5x7','panels'=>['front'=>['text'=>'Original greeting','image'=>$marker]]],
    'faces'=>array_fill_keys(['front','left','right','back'],$marker),'defaultView'=>'open',
    'media'=>['clips'=>[['id'=>$clip,'url'=>'https://youtu.be/abcdefghijk']],
        'hotspots'=>['left'=>[['clip'=>$clip,'x'=>0,'y'=>0,'w'=>1,'h'=>1]]]]];
$photoData=['width'=>100,'height'=>100,'preview'=>$marker,'image'=>$marker,'layers'=>[['image'=>$marker,'opacity'=>0.5]]];
$cardId=az_id();
$card=['id'=>$cardId,'kind'=>'card','revision'=>0,'name'=>'Spring greeting','data'=>$cardData];
az_creative_save($card,2);
$otherId=az_id();
az_creative_save(['id'=>$otherId,'kind'=>'card','revision'=>0,'name'=>'Other design',
    'data'=>['design'=>['version'=>1,'size'=>'4x6','panels'=>[]],'faces'=>array_fill_keys(['front','left','right','back'],['$asset'=>$otherAsset])]],3);
az_creative_publish($other,['id'=>$otherId,'revision'=>1]);
lib_ok(!az_creative_library_ready($db),'New library is additive and does not change old schema at startup.');
$original=az_creative_project($cardId,2);
$templateId=az_id();
$template=['id'=>$templateId,'name'=>'Celebrations','sourceId'=>$cardId,'sourceRevision'=>1];
lib_denied(fn()=>az_creative_template_create(3,$template),404);
lib_denied(fn()=>az_creative_template_create(2,array_replace($template,['sourceRevision'=>2])),409);
lib_ok(az_creative_template_create(2,$template)['revision']===1,'Create reusable template.');
lib_ok(az_creative_template_create(2,$template)['revision']===1,'Template retry does not create a second design.');
$copy=az_creative_project($templateId,2);
lib_ok($copy['kind']==='template' && $copy['payload']===$original['payload'],'Editable template preserves every design field and media reference.');
lib_ok(count(az_creative_project_list(2,'card',1)['items'])===1 && count(az_creative_project_list(2,'template',1)['items'])===1,'Separate card and template lists.');
lib_denied(fn()=>az_creative_project($templateId,3),404);
lib_denied(fn()=>az_creative_publish($author,['id'=>$templateId,'revision'=>1]),409);
az_creative_template_rename(2,['id'=>$templateId,'revision'=>1,'name'=>'Holiday template']);
lib_denied(fn()=>az_creative_template_rename(3,['id'=>$templateId,'revision'=>2,'name'=>'Other name']),409);
lib_ok(az_creative_project($cardId,2)===$original,'Renaming a template does not touch the original card.');
$newId=az_id();$newData=json_decode($copy['payload'],true);
$newData['design']['panels']['front']['text']='A new card from the template';
az_creative_save(['id'=>$newId,'kind'=>'card','revision'=>0,'name'=>'New holiday card','data'=>$newData],2);
lib_ok(az_creative_project($templateId,2)['payload']===$copy['payload'],'Using a template as a new card leaves the template unchanged.');
az_creative_remove_publication($templateId,2,2,true);
lib_ok(az_creative_project($newId,2)['name']==='New holiday card','Removing a template leaves its derived designs.');
lib_ok(!az_creative_library_ready($db),'Templates preserve existing draft storage.');

$photos=az_creative_collection_save(2,['kind'=>'photo','name'=>'Holidays']);
$cards=az_creative_collection_save(2,['kind'=>'card','name'=>'Holidays']);
lib_ok($photos['id']!==$cards['id'],'Photo and card collections are distinct.');
lib_denied(fn()=>az_creative_collection_save(2,['kind'=>'card','name'=>'holidays']),409);
$foreign=az_creative_collection_save(3,['kind'=>'card','name'=>'Private folder']);
lib_denied(fn()=>az_creative_library_projects(2,'card',1,$foreign['id']),404);
$photoId=az_id();
az_creative_save(['id'=>$photoId,'kind'=>'photo','revision'=>0,'name'=>'Filed photo','data'=>$photoData,'collectionId'=>$photos['id']],2);
lib_ok(az_creative_library_projects(2,'photo',1,$photos['id'])['items'][0]['id']===$photoId,'New photos are filed in the selected account collection.');
lib_denied(fn()=>az_creative_save(['id'=>az_id(),'kind'=>'card','revision'=>0,'name'=>'Invalid folder','data'=>$cardData,'collectionId'=>$foreign['id']],2),404);
lib_denied(fn()=>az_creative_collection_move(2,['kind'=>'card','projectId'=>$photoId,'collectionId'=>$cards['id']]),400);
lib_denied(fn()=>az_creative_collection_move(2,['kind'=>'card','projectId'=>$cardId,'collectionId'=>$foreign['id']]),404);
az_creative_collection_move(2,['kind'=>'card','projectId'=>$cardId,'collectionId'=>$cards['id'],'previousCollectionId'=>'']);
lib_ok(az_creative_library_projects(2,'card',1,$cards['id'])['items'][0]['collectionId']===$cards['id'],'Cards can be moved into a collection.');
lib_denied(fn()=>az_creative_collection_move(2,['kind'=>'card','projectId'=>$cardId,'collectionId'=>'','previousCollectionId'=>'']),409);
$renamed=az_creative_collection_save(2,['kind'=>'card','id'=>$cards['id'],'revision'=>1,'name'=>'Travel']);
lib_denied(fn()=>az_creative_collection_save(2,['kind'=>'card','id'=>$cards['id'],'revision'=>1,'name'=>'Stale']),409);
lib_ok($renamed['revision']===2 && az_creative_library_projects(2,'card',1,$cards['id'])['items'][0]['id']===$cardId,'Rename retains membership.');
az_creative_collection_delete(2,['kind'=>'card','id'=>$cards['id'],'revision'=>2]);
lib_ok(count(az_creative_library_projects(2,'card',1,'unfiled')['items'])===2,'Deleting a collection keeps its cards, now unfiled.');
lib_ok(count(az_creative_library_projects(2,'photo',1,$photos['id'])['items'])===1,'Card collection changes do not affect photos.');
for($i=0;$i<24;$i++) az_creative_save(['id'=>az_id(),'kind'=>'photo','revision'=>0,'name'=>'Photo '.$i,'data'=>$photoData,'collectionId'=>$photos['id']],2);
$first=az_creative_library_projects(2,'photo',1,$photos['id']);$second=az_creative_library_projects(2,'photo',2,$photos['id']);
lib_ok(count($first['items'])===24 && $first['hasMore'] && count($second['items'])===1 && !$second['hasMore'],'Collection filtering precedes pagination.');

az_creative_publish($author,['id'=>$cardId,'revision'=>1,'protectVideos'=>true,'password'=>'fixture-video-password']);
az_creative_publish($author,['id'=>$newId,'revision'=>1]);
$privateId=az_id();az_creative_save(['id'=>$privateId,'kind'=>'card','revision'=>0,'name'=>'Private draft','data'=>$cardData],2);
$privatePost=az_creator_club_save_post($author,['title'=>'Private Club greeting','audience'=>'followers'],false,$db);
az_creative_publish($author,['id'=>$privateId,'revision'=>1,'postId'=>$privatePost['id']]);
$initial=az_creative_gallery_state(2);
lib_ok(!$initial['enabled'] && !$initial['url'] && count($initial['cards'])===2,'Only public card releases can be chosen.');
lib_denied(fn()=>az_creative_public_gallery(2,null,'',1),404);
$state=az_creative_gallery_group_save(2,['name'=>'Holidays','description'=>'A special collection','cards'=>[$cardId]]);
$group=$state['collections'][0];
lib_denied(fn()=>az_creative_gallery_group_save(2,['name'=>'Restricted','cards'=>[$privateId]]),404);
lib_denied(fn()=>az_creative_gallery_save(2,['displayName'=>'Studio','theme'=>'rose','enabled'=>true,'cover'=>$otherId]),404);
$state=az_creative_gallery_save(2,['displayName'=>'Creative <Studio>','bio'=>"Seasonal cards\nFrom our studio",'theme'=>'teal','enabled'=>true,'cover'=>$cardId,'revision'=>0]);
lib_ok($state['url']!==null && $state['cover']===$cardId && $state['theme']==='teal','Opt-in public gallery with a custom theme and cover.');
$public=az_creative_public_gallery(2,null,'',1);
lib_ok(count($public['cards'])===2 && $public['coverCard']['id']===$cardId,'Public gallery omits private and Club designs.');
$themed=az_creative_public_gallery(2,null,$group['id'],1);
lib_ok(count($themed['cards'])===1 && $themed['cards'][0]['id']===$cardId && $themed['selected']['name']==='Holidays','Themed collections have their own filtered share link.');
lib_denied(fn()=>az_creative_gallery_save(2,['displayName'=>'Stale','theme'=>'rose','enabled'=>true,'revision'=>0]),409);
lib_denied(fn()=>az_creative_gallery_group_save(3,['id'=>$group['id'],'revision'=>1,'name'=>'Other','cards'=>[$otherId]]),404);
$state=az_creative_gallery_group_save(2,['id'=>$group['id'],'revision'=>1,'name'=>'Celebrations','description'=>'A collection','cards'=>[$cardId]]);
lib_ok($state['collections'][0]['id']===$group['id'] && str_contains($state['collections'][0]['url'],$group['id']),'Renamed gallery collection keeps its share link.');
az_social_save(['revision'=>1,'visibility'=>'members','handle'=>'gallery-fixture'],2);
lib_denied(fn()=>az_creative_public_gallery(2,null,'',1),404);
lib_ok(count(az_creative_public_gallery(2,$fan,'',1)['cards'])===2,'Member-only profile visibility is honored.');
az_social_save(['revision'=>2,'visibility'=>'public','handle'=>'gallery-fixture'],2);

$draft=['card'=>$cardId,'recipient'=>'Sam <family>','sender'=>'Taylor','message'=>"Happy birthday!\nEnjoy your card.",'animation'=>'tap'];
lib_denied(fn()=>az_creative_greeting_save(3,$draft),404);
lib_denied(fn()=>az_creative_greeting_save(2,array_replace($draft,['card'=>$privateId])),404);
lib_denied(fn()=>az_creative_greeting_save(2,array_replace($draft,['message'=>str_repeat('x',2001)])),400);
$greeting=az_creative_greeting_save(2,$draft);
$another=az_creative_greeting_save(2,array_replace($draft,['recipient'=>'Other friend','animation'=>'auto']));
lib_ok($greeting['id']!==$another['id'] && !az_creative_greetings(3,1)['greetings'],'Personal links are independent and owner-managed.');
$received=az_creative_digital_public($greeting['id'],null);
lib_ok($received['greeting']['message']===$draft['message'] && !az_creative_card_is_unlocked($received['card']),'Guest greeting uses the published artwork and existing video protection.');
lib_denied(fn()=>az_creative_card_unlock($received['card'],'wrong-password'),403);
az_creative_card_unlock($received['card'],'fixture-video-password');
lib_ok(az_creative_card_is_unlocked($received['card']),'The original card password remains valid.');
$updated=az_creative_greeting_save(2,array_replace($draft,['id'=>$greeting['id'],'revision'=>1,'message'=>'Updated greeting','animation'=>'auto']));
lib_ok($updated['url']===$greeting['url'] && $updated['revision']===2,'Editing retains the personal link.');
lib_denied(fn()=>az_creative_greeting_save(2,array_replace($draft,['id'=>$greeting['id'],'revision'=>1])),409);
lib_denied(fn()=>az_creative_greeting_save(3,array_replace($draft,['id'=>$greeting['id'],'revision'=>2,'card'=>$otherId])),409);
az_creative_greeting_revoke(3,['id'=>$greeting['id']]);
lib_ok(az_creative_digital_public($greeting['id'],null)['greeting']['message']==='Updated greeting','Another owner cannot revoke a greeting.');
az_creative_save(array_replace($card,['revision'=>1,'name'=>'New public artwork']),2);
az_creative_publish($author,['id'=>$cardId,'revision'=>2,'protectVideos'=>true,'password'=>'']);
$received=az_creative_digital_public($greeting['id'],null);
lib_ok($received['card']['name']==='New public artwork' && !az_creative_card_is_unlocked($received['card']),'Republishing updates greeting artwork, preserving password protection and resetting older grants.');
lib_ok(!str_contains(json_encode(az_creative_public_gallery(2,null,'',1)),$greeting['id']),'Personal share links are never listed publicly.');
az_creative_greeting_revoke(2,['id'=>$greeting['id']]);
lib_denied(fn()=>az_creative_digital_public($greeting['id'],null),404);
lib_ok(az_creative_card($cardId,null)['name']==='New public artwork','Revocation leaves the underlying published card.');
$groupRevision=$state['collections'][0]['revision'];
$post=az_creator_club_save_post($author,['title'=>'Members only','audience'=>'followers'],false,$db);
az_creative_publish($author,['id'=>$cardId,'revision'=>2,'postId'=>$post['id']]);
lib_denied(fn()=>az_creative_digital_public($another['id'],$author),404);
$state=az_creative_gallery_state(2);
lib_ok($state['cover']==='' && !$state['collections'][0]['cards'] && $state['collections'][0]['revision']>$groupRevision,'Changing a public release to Club removes its public gallery and digital references.');
az_creative_publish($author,['id'=>$cardId,'revision'=>2]);
lib_denied(fn()=>az_creative_digital_public($another['id'],null),404);
$new=az_creative_greeting_save(2,$draft);
az_creative_remove_publication($cardId,2,2,false);
lib_denied(fn()=>az_creative_digital_public($new['id'],null),404);
az_creative_publish($author,['id'=>$cardId,'revision'=>2]);
lib_denied(fn()=>az_creative_digital_public($new['id'],null),404);
$state=az_creative_gallery_state(2);
az_creative_gallery_save(2,['enabled'=>false,'displayName'=>'Creative studio','theme'=>'teal','revision'=>$state['revision']]);
lib_denied(fn()=>az_creative_public_gallery(2,null,'',1),404);
lib_ok(az_creative_card($cardId,null)['name']==='New public artwork','Disabling the customized gallery leaves published card links available.');
$db->exec('DROP TABLE creative_digital_greetings');
lib_ok(!az_creative_library_ready($db),'Interrupted migration is detectable.');
az_creative_library_db();
lib_ok(az_creative_library_ready($db) && count(az_creative_library_projects(2,'photo',1,$photos['id'])['items'])===24,'Repair preserves previous library records.');
echo "Creative library, templates, collections, galleries, and personalized greetings: $checks checks passed.\n";
