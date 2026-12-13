<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit;
require __DIR__.'/../config/database.php';
require __DIR__.'/../app/core.php';
$db=connect();
$existing=array_column($db->command(['listCollections'=>1,'nameOnly'=>true]),'name');
$names=array_merge(['_counters'],array_keys($db->schema['collections']));
foreach(array_intersect($existing,$names) as $name)
    if(one($name)) throw new RuntimeException("Refusing populated collection: $name");
foreach($names as $name){
    if(!in_array($name,$existing,true)){
        $spec=['create'=>$name];
        if($name!=='_counters'){
            $fields=$db->schema['collections'][$name]['fields'];
            $spec['validator']=['$jsonSchema'=>['bsonType'=>'object','required'=>array_merge(['id'],array_keys($fields)),
                'properties'=>['id'=>['bsonType'=>['int','long'],'minimum'=>1]]]];
        }
        $db->command($spec);
    }
    if($name==='_counters') continue;
    $indexes=[];
    foreach(['id'=>true]+$db->schema['collections'][$name]['indexes'] as $fields=>$unique){
        $index=['key'=>array_fill_keys(explode(',',$fields),1),'name'=>str_replace(',','_',$fields).'_idx','unique'=>$unique];
        if(in_array($fields,['work_email','username','employee_no','sku','serial_no','code'],true)) $index['collation']=['locale'=>'en','strength'=>2];
        $indexes[]=$index;
    }
    $db->command(['createIndexes'=>$name,'indexes'=>$indexes]);
}
$db->beginTransaction();
$perms=[];
foreach($db->schema['roles'] as $role){
    $permissions=$role['permissions'];
    unset($role['permissions']);
    $r=add('roles',$role);
    foreach($permissions as $code){
        $p=$perms[$code]??=add('permissions',['code'=>$code]);
        add('role_permissions',['role_id'=>$r,'permission_id'=>$p]);
    }
}
$db->commit();
echo "MongoDB collections, indexes and roles initialized.\n";
