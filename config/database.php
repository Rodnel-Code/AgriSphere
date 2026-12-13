<?php
declare(strict_types=1);
date_default_timezone_set('UTC');
function setting(string $name): string {
    $value = getenv("AIES_$name");
    if(!$value && $name==='KEY'){
        $path=dirname(__DIR__,3).'/private/AgriSphere2/recovery.key';
        if(is_file($path)) $value=trim(file_get_contents($path));
    }
    if (!$value) throw new RuntimeException("Missing AIES_$name");
    return $value;
}
require_once __DIR__.'/../app/MongoStore.php';

function connect(): MongoStore {
    $name=getenv('AIES_DB') ?: 'agrisphere';
    if(!preg_match('/^[a-zA-Z0-9_]+$/D',$name)) throw new RuntimeException('Invalid database name');
    $uri=getenv('AIES_MONGODB_URI');
    if(!$uri){
        $path=getenv('AIES_MONGODB_FILE') ?: dirname(__DIR__,3).'/private/AgriSphere2/mongodb.uri';
        $uri=is_file($path)?trim(file_get_contents($path)):'';
    }
    if(!preg_match('~^mongodb(\\+srv)?://~',$uri)) throw new RuntimeException('Configure AIES_MONGODB_URI');
    return new MongoStore($uri,$name);
}
