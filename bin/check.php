<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit;
require __DIR__.'/../config/database.php';
try {
    $db=connect();
    $db->command(['ping'=>1]);
    echo "Connected to MongoDB.\n";
    $names=array_column($db->command(['listCollections'=>1,'nameOnly'=>true]),'name');
    $missing=array_diff(array_keys($db->schema['collections']),$names);
    echo count($missing)." application collections missing.\n";
    if($missing) exit(2);
} catch(MongoDB\Driver\Exception\AuthenticationException $e){
    fwrite(STDERR,"MongoDB authentication failed. Update the database user connection URI.\n");
    exit(1);
} catch(Throwable $e){
    fwrite(STDERR,"MongoDB configuration or connection error (".get_class($e).").\n");
    exit(1);
}
