<?php
declare(strict_types=1);
use MongoDB\Driver\{Manager,Session,Command,Query,BulkWrite,ReadConcern,WriteConcern};

final class MongoStore {
    private Manager $manager;
    private ?Session $session=null;
    public array $schema;
    private array $cache=[];
    public function __construct(#[SensitiveParameter] string $uri,private string $name){
        $this->manager=new Manager($uri,['serverSelectionTimeoutMS'=>8000,'appname'=>'AgriSphere2']);
        $this->schema=json_decode(file_get_contents(__DIR__.'/../database/migrations/mongo.json'),true,64,JSON_THROW_ON_ERROR);
    }
    public function beginTransaction(): void {
        $this->cache=[];
        $this->session=$this->manager->startSession();
        $this->session->startTransaction(['readConcern'=>new ReadConcern('snapshot'),'writeConcern'=>new WriteConcern('majority')]);
    }
    public function inTransaction(): bool {return $this->session?->isInTransaction()??false;}
    public function rollBack(): void {if($this->inTransaction()) $this->session->abortTransaction();}
    public function commit(): void {
        for($i=0;;$i++){
            try {$this->session->commitTransaction();return;}
            catch(MongoDB\Driver\Exception\RuntimeException $e){
                if($i>=2||!$e->hasErrorLabel('UnknownTransactionCommitResult')) throw $e;
            }
        }
    }
    private function options(): array {return $this->inTransaction()?['session'=>$this->session]:[];}
    public function command(array $cmd): array {
        $cursor=$this->manager->executeCommand($this->name,new Command($cmd),$this->options());
        $cursor->setTypeMap(['root'=>'array','document'=>'array','array'=>'array']);
        return $cursor->toArray();
    }
    public function find(string $table,array $filter=[],array $options=[]): array {
        $cursor=$this->manager->executeQuery("$this->name.$table",new Query($filter,$options+['projection'=>['_id'=>0]]),$this->options());
        $cursor->setTypeMap(['root'=>'array','document'=>'array','array'=>'array']);
        return $cursor->toArray();
    }
    public function get(string $table,int $id): ?array {
        return $this->cache[$table][$id]??=$this->find($table,['id'=>$id],['limit'=>1])[0]??null;
    }
    private function write(string $table,BulkWrite $bulk): MongoDB\Driver\WriteResult {
        if(!$this->inTransaction()) throw new LogicException('Transaction required');
        unset($this->cache[$table]);
        return $this->manager->executeBulkWrite("$this->name.$table",$bulk,$this->options());
    }
    private function validate(string $table,array $data): void {
        $definition=$this->schema['collections'][$table]??throw new LogicException('Unknown collection');
        foreach($data as $key=>$v){
            $type=$definition['fields'][$key]??throw new LogicException("Unknown field $table.$key");
            check($v!==null||$type==='?',"Missing $key");
            if($v!==null&&isset($definition['refs'][$key]))
                check(is_int($v)&&$this->get($definition['refs'][$key],$v),"Invalid $key",409);
        }
        if(isset($data['qty'])) check(bccomp((string)$data['qty'],'0',3)>0,'Positive quantity required');
    }
    private function prepareRow(string $table,array $data): array {
        foreach($this->schema['collections'][$table]['fields'] as $key=>$type){
            if(!array_key_exists($key,$data)) $data[$key]=match($type){'now'=>now(),'zero'=>0,default=>null};
        }
        foreach(['qty','on_hand','reserved','target_qty','reorder_point'] as $field){
            if(isset($data[$field])) $data[$field]=bcadd((string)$data[$field],'0',3);
        }
        $this->validate($table,$data);
        return $data;
    }
    public function insert(string $table,array $data): int {
        $data=$this->prepareRow($table,$data);
        $seq=$this->command(['findAndModify'=>'_counters','query'=>['_id'=>$table],'update'=>['$inc'=>['value'=>1]],'upsert'=>true,'new'=>true]);
        $id=$seq[0]['value']['value'];
        $bulk=new BulkWrite();
        $bulk->insert(['_id'=>$id,'id'=>$id]+$data);
        $this->write($table,$bulk);
        return $id;
    }
    public function bulkInsert(string $table,array $rows): array {
        if(!$rows) return [];
        $prepared=[];
        foreach($rows as $row) $prepared[]=$this->prepareRow($table,$row);
        $count=count($prepared);
        $seq=$this->command(['findAndModify'=>'_counters','query'=>['_id'=>$table],'update'=>['$inc'=>['value'=>$count]],'upsert'=>true,'new'=>true]);
        $end=$seq[0]['value']['value'];
        $id=$end-$count+1;
        $bulk=new BulkWrite();
        $ids=[];
        foreach($prepared as $data){
            $bulk->insert(['_id'=>$id,'id'=>$id]+$data);
            $ids[]=$id++;
        }
        $this->write($table,$bulk);
        return $ids;
    }
    public function update(string $table,array $filter,array $data): int {
        if($table==='audit_events'||!$filter) throw new LogicException('Update denied');
        $this->validate($table,$data);
        $bulk=new BulkWrite();
        $bulk->update($filter,['$set'=>$data],['multi'=>true]);
        return $this->write($table,$bulk)->getMatchedCount();
    }
    public function remove(string $table,array $filter): void {
        if(!$filter||!in_array($table,['request_limits','branch_grants','ticket_skills'],true)) throw new LogicException('Delete denied');
        $bulk=new BulkWrite();
        $bulk->delete($filter);
        $this->write($table,$bulk);
    }
}
function many(string $t,array $filter=[],array $options=[]): array {global $db;return $db->find($t,$filter,$options);}
function one(string $t,array $filter=[],array $options=[]): ?array {
    global $db;
    if(array_keys($filter)===['id']&&is_int($filter['id'])&&!$options) return $db->get($t,$filter['id']);
    return many($t,$filter,['limit'=>1]+$options)[0]??null;
}
function must(string $t,int|array $filter,array $options=[]): array {
    $r=one($t,is_int($filter)?['id'=>$filter]:$filter,$options);
    check($r,'Record unavailable',404);
    return $r;
}
function add(string $t,array $data): int {global $db;return $db->insert($t,$data);}
function addMany(string $t,array $rows): array {global $db;return $db->bulkInsert($t,$rows);}
function change(string $t,int $id,array $data): void {global $db;check($db->update($t,['id'=>$id],$data)===1,'Record unavailable',404);}
function modify(string $t,array $filter,array $data): void {global $db;$db->update($t,$filter,$data);}
function removeDocs(string $t,array $filter): void {global $db;$db->remove($t,$filter);}
function totalQty(string $t,array $filter): string {
    $total='0';
    foreach(many($t,$filter) as $row) $total=bcadd($total,(string)$row['qty'],3);
    return $total;
}
