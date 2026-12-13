<?php
declare(strict_types=1);
ini_set('display_errors','0');
if(!isset($_GET['r'])){
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://lh3.googleusercontent.com https://www.gravatar.com; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
    if(isset($_GET['view'])){
        $view=$_GET['view'];
        if(!is_string($view)||!preg_match('/^[a-z0-9_]+$/D',$view)||!is_file($path=__DIR__.'/../resources/stitch/'.$view.'.html')){
            http_response_code(404);exit;
        }
        if(in_array($view,['01','01a','01c','01d','01e','02'],true)){
            header('Content-Type: text/plain; charset=utf-8');
            readfile($path);exit;
        }
        $_GET['r']='session';
    } else {
        readfile(__DIR__.'/../resources/home.html');exit;
    }
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
require __DIR__.'/../config/database.php';
require __DIR__.'/../app/core.php';
require __DIR__.'/../app/auth.php';
require __DIR__.'/../app/mail.php';
require __DIR__.'/../app/resources.php';
require __DIR__.'/../app/operations.php';
require __DIR__.'/../app/service.php';
try {
    $method=$_SERVER['REQUEST_METHOD'];
    check(in_array($method,['GET','POST','PATCH','DELETE'],true),'Method not allowed',405);
    $resource=$_GET['r']??'';
    check(is_string($resource)&&preg_match('/^[a-z_]{1,45}$/D',$resource),'Invalid route',404);
    $id=filter_var($_GET['id']??0,FILTER_VALIDATE_INT);
    check($id!==false && $id>=0,'Invalid id');
    $input=[];
    if($method!=='GET'){
        // Custom header forces cross-origin browser writes through an ungranted CORS preflight.
        check(($_SERVER['HTTP_X_AIES']??'')==='1' && ($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')==='same-origin','Invalid request origin',403);
        check(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0])==='application/json','JSON required',415);
        $raw=file_get_contents('php://input',false,null,0,65537);
        check(strlen($raw)<=65536,'Body too large',413);
        $input=json_decode($raw?:'{}',true,16);
        check(is_array($input),'Invalid JSON',400);
    }
    $db=connect();
    $permissions=[];
    $db->beginTransaction();
    $result=dispatchRequest();
    if(isset($view)){
        check($method==='GET','GET required',405);
        $level=$result['scope'];
        if($view==='01b') check(in_array($level,['full','reset','temporary'],true),'Password session required',403);
        elseif($view==='01f') check($level==='setup','Setup session required',403);
        else {
            check($level==='full','Sign in required',403);
            $suffix=['manager'=>'branch_manager','sales'=>'sales_rep','warehouse'=>'','supervisor'=>''][$user['role']]??$user['role'];
            if(str_starts_with($view,'03_')) check($view==='03_'.$suffix,'Dashboard unavailable',403);
            else permit([
                '04'=>'stock service overview','05'=>'service manage field overview',
                '06'=>'manage hr field overview','07'=>'buy warehouse inspect overview',
                '08'=>'inspect warehouse service overview','09'=>'maintain overview','10'=>'admin audit',
                '11'=>'inspect warehouse overview'
            ][$view]??'none');
        }
        $db->commit();
        header('Content-Type: text/plain; charset=utf-8');
        readfile($path);exit;
    }
    $db->commit();
    $encoded=json_encode(['data'=>deliverPending($result)],JSON_THROW_ON_ERROR);
    if(isset($cookieToken)) setcookie('aies_session',$cookieToken,[
        'expires'=>$cookieToken===''?1:0,'path'=>dirname($_SERVER['SCRIPT_NAME'])?:'/',
        'secure'=>!empty($_SERVER['HTTPS']) || getenv('AIES_SECURE')!=='0','httponly'=>true,'samesite'=>'Strict']);
    echo $encoded;
} catch(Throwable $e) {
    if(isset($db)&&$db->inTransaction()) $db->rollBack();
    $status=$e instanceof ApiError?$e->getCode():500;
    if($e instanceof ApiError && $status===409) error_log('API conflict: '.$e->getMessage());
    if($e instanceof ApiError && $status===409) error_log('API conflict: '.$e->getMessage());
    if($e instanceof MongoDB\Driver\Exception\Exception){
        error_log('MongoDB request failure '.get_class($e).' '.$e->getCode().': '.$e->getMessage());
        $status=in_array($e->getCode(),[11000,112,121,251],true)?409:503;
        if($e instanceof MongoDB\Driver\Exception\BulkWriteException && $e->getWriteResult()->getWriteErrors()){
            $status=409;
            foreach($e->getWriteResult()->getWriteErrors() as $writeError)
                error_log('MongoDB write error '.$writeError->getCode().': '.$writeError->getMessage());
        }
    }
    if($status===500) error_log(get_class($e).' '.$e->getCode().' in '.basename($e->getFile()).':'.$e->getLine());
    http_response_code($status);
    echo json_encode(['error'=>$e instanceof ApiError?$e->getMessage():($status===409?'Conflicting or invalid record':'Server error')]);
}
function dispatchRequest(): mixed {
    global $method,$resource,$id;
    if($method==='GET' && $resource==='options') return [
        'roles'=>many('roles',['privileged'=>0],['projection'=>['_id'=>0,'id'=>1,'name'=>1]]),
        'branches'=>many('branches',['active'=>1],['projection'=>['_id'=>0,'id'=>1,'name'=>1,'code'=>1]])];
    if($method==='POST' && in_array($resource,['register','login','forgot','verify','recover','help'],true)) return publicAuth($resource);
    authenticate();
    if($method==='GET' && $resource==='session'){
        global $session;
        return ['scope'=>$session['scope'],'me'=>$session['scope']==='full'?readResource('me',0):null];
    }
    if($method==='GET' && $resource==='bundle'){
        $keys=explode(',',(string)($_GET['keys']??''));
        check(count($keys)<=16);
        $data=[];
        foreach(array_unique($keys) as $key){
            check(preg_match('/^[a-z_]+$/D',$key)&&$key!=='suggest');
            $data[$key]=readResource($key,0);
        }
        return $data;
    }
    if($method==='GET') return readResource($resource,$id);
    if($method==='POST' && in_array($resource,['logout','password','codes','ack','approve','reject','unlock','deactivate','role','temporary','create_user','resend_account'],true)) return accountAction($resource,$id);
    $result=writeResource($resource,$id,$method);
    audit($method.'_'.$resource,$result['id']??($id?:null));
    return $result;
}
