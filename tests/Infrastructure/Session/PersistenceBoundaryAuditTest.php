<?php
declare(strict_types=1);
namespace ExecKernelApi\Tests\Infrastructure\Session;

use ExecKernel\Domain\Session\{Context,History,SessionState};
use ExecKernel\Exception\{DependencyFailureException,SessionPersistenceConflictException,SessionExpiredException,SessionIntegrityException,InvalidSessionStateException};
use ExecKernel\SessionStore\HmacSessionIntegritySigner;
use ExecKernelApi\Application\Session\SessionSnapshot;
use ExecKernelApi\Infrastructure\Session\{PdoSessionStore,InMemorySessionStore};
use ExecKernelApi\Infrastructure\Deployment\SqliteDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

final class PersistenceBoundaryAuditTest extends TestCase
{
    private string $dir;
    protected function setUp():void {
        $this->dir=sys_get_temp_dir().'/ek-c-'.bin2hex(random_bytes(8));mkdir($this->dir,0700);
    }
    protected function tearDown():void {
        foreach(glob($this->dir.'/*')?:[] as $p)unlink($p);
        rmdir($this->dir);
    }
    private function db():PDO {
        $p=SqliteDatabase::connect($this->dir.'/sessions.sqlite');
        SqliteDatabase::migrate($p,dirname(__DIR__,3).'/database/migrations');
        return $p;
    }
    private function snapshot(string $id='s',mixed $v=1.0,int $time=100,?int $alias=0):SessionSnapshot {
        return new SessionSnapshot($id,new SessionState('fixture',-2,new Context(['v'=>$v,'z'=>-0.0]),new History([],[-2]),$time,$time,$time,'1.2.0','1.0',$alias),'es');
    }
    private function row(PDO $p,string $id='s'):array {
        $q=$p->prepare('SELECT * FROM execkernel_sessions WHERE session_id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:[];
    }
    public function testExactTypedReadbackAfterReconnect():void {
        $p=$this->db();$store=new PdoSessionStore($p);
        $s=$this->snapshot();$store->save($s);$row=$this->row($p);
        self::assertStringContainsString('"v":1.0',$row['payload_json']);
        $other=new PdoSessionStore($this->db());
        self::assertSame($s->state->toArray(),$other->load('s')->state->toArray());
        self::assertSame('es',$other->load('s')->lang);
    }
    public function testCorruptionIsVisibleAndEvidencePreserved():void {
        $p=$this->db();$store=new PdoSessionStore($p);$store->save($this->snapshot());
        $p->exec("UPDATE execkernel_sessions SET payload_json='{' WHERE session_id='s'");
        try{$store->load('s');self::fail('Corruption silently hidden');}
        catch(InvalidSessionStateException){}
        self::assertSame('{',$this->row($p)['payload_json']);
    }
    public function testDuplicatedProjectionCannotDisagreeWithPayload():void {
        $p=$this->db();$store=new PdoSessionStore($p);$store->save($this->snapshot());
        $p->exec("UPDATE execkernel_sessions SET current_node_id=99 WHERE session_id='s'");
        try{$store->load('s');self::fail('Contradictory row loaded');}
        catch(InvalidSessionStateException){}
        self::assertSame(99,$this->row($p)['current_node_id']);
    }
    public function testExpiredCandidateCannotEraseNewerSession():void {
        $p=$this->db();$store=new PdoSessionStore($p,ttlSeconds:60);
        $store->save($this->snapshot(time:time()));
        $before=$this->row($p);
        try{$store->save($this->snapshot(time:100));self::fail('Expired write acknowledged');}
        catch(SessionExpiredException){}
        self::assertSame($before,$this->row($p));
    }
    public function testIgnoredInsertCannotBeAcknowledged():void {
        $p=$this->db();$store=new PdoSessionStore($p);
        $p->exec("CREATE TRIGGER ignore_insert BEFORE INSERT ON execkernel_sessions BEGIN SELECT RAISE(IGNORE); END");
        $this->expectException(DependencyFailureException::class);
        $store->save($this->snapshot());
    }
    public function testIgnoredDeleteCannotBeAcknowledged():void {
        $p=$this->db();$store=new PdoSessionStore($p);$store->save($this->snapshot());
        $p->exec("CREATE TRIGGER ignore_delete BEFORE DELETE ON execkernel_sessions BEGIN SELECT RAISE(IGNORE); END");
        $this->expectException(DependencyFailureException::class);
        $store->delete('s');
    }
    public function testCreateAndCasAcrossTwoConnectionsAndDeleteCannotResurrect():void {
        $a=new PdoSessionStore($this->db());$b=new PdoSessionStore($this->db());
        self::assertTrue(method_exists($a,'createIfAbsent')&&method_exists($a,'saveIfUnchanged'));
        $a->createIfAbsent($this->snapshot());
        $old=$a->load('s');$second=$b->load('s');
        try{$b->createIfAbsent($this->snapshot(v:9));self::fail('ID collision overwrote state');}catch(SessionPersistenceConflictException){}
        $a->saveIfUnchanged($old,$this->snapshot(v:1));
        try{$b->saveIfUnchanged($second,$this->snapshot(v:2));self::fail('Stale write accepted');}catch(SessionPersistenceConflictException){}
        self::assertSame(1,$b->load('s')->state->context->get('v'));
        $latest=$a->load('s');$b->delete('s');
        try{$a->saveIfUnchanged($latest,$this->snapshot(v:3));self::fail('Deleted state resurrected');}catch(SessionPersistenceConflictException){}
        self::assertNull($b->load('s'));
        $b->createIfAbsent($this->snapshot(v:1));
        try{$a->saveIfUnchanged($latest,$this->snapshot(v:3));self::fail('ABA accepted');}catch(SessionPersistenceConflictException){}
        self::assertSame(1,$a->load('s')->state->context->get('v'));
    }
    public function testOptionalSessionBoundSignerRejectsTamperAndTransplant():void {
        $p=$this->db();
        self::assertTrue(in_array('signature',array_column($p->query('PRAGMA table_info(execkernel_sessions)')->fetchAll(PDO::FETCH_ASSOC),'name'),true));
        $store=new PdoSessionStore($p,integrity:new HmacSessionIntegritySigner('synthetic-key'));
        $store->save($this->snapshot());$store->save($this->snapshot('t'));
        $signature=$this->row($p)['signature'];
        self::assertNotSame($signature,$this->row($p,'t')['signature']);
        $p->prepare("UPDATE execkernel_sessions SET signature=? WHERE session_id='t'")->execute([$signature]);
        try{$store->load('t');self::fail('Transplanted signature accepted');}catch(SessionIntegrityException){}
        self::assertSame($signature,$this->row($p,'t')['signature']);
        $p->exec("UPDATE execkernel_sessions SET payload_json=replace(payload_json,'\"v\":1.0','\"v\":1') WHERE session_id='s'");
        try{$store->load('s');self::fail('Typed tamper accepted');}catch(SessionIntegrityException){}
        self::assertNotEmpty($this->row($p));
    }
    public function testMemoryConditionalStoreAndExpiry():void {
        $now=100;$clock=static function()use(&$now){return $now;};
        $store=new InMemorySessionStore([],10,$clock);
        self::assertTrue(method_exists($store,'createIfAbsent')&&method_exists($store,'saveIfUnchanged'));
        $store->createIfAbsent($this->snapshot());$old=$store->load('s');
        $now=110;self::assertNotNull($store->load('s'));
        $now=111;self::assertNull($store->load('s'));
        try{$store->saveIfUnchanged($old,$this->snapshot(time:111));self::fail('Expired state resurrected');}catch(SessionPersistenceConflictException){}
        self::assertNull($store->load('s'));
    }
    public function testMigrationPreservesReleasePayloadAndLedgerWithoutInventingRevision():void {
        $dir=$this->dir.'/migrations';mkdir($dir,0700);
        $source=dirname(__DIR__,3).'/database/migrations/';
        copy($source.'001_create_execkernel_sessions.sql',$dir.'/001_create_execkernel_sessions.sql');
        try {
            $pdo=SqliteDatabase::connect($this->dir.'/sessions.sqlite');
            SqliteDatabase::migrate($pdo,$dir);
            $hash=$pdo->query("SELECT sha256 FROM schema_migrations WHERE name='001_create_execkernel_sessions.sql'")->fetchColumn();
            self::assertSame('feb1c9af264e50f3f9a6440d926f24f0784231f9529441275318ef2d45281174',$hash);
            $legacy=$this->snapshot(alias:42)->state->toArray();unset($legacy['graph_code']);
            $legacy['history']['overflow_policy']='truncate';
            $bytes=json_encode($legacy,JSON_THROW_ON_ERROR);
            $pdo->prepare('INSERT INTO execkernel_sessions VALUES (?,?,?,?,?,?,?,?)')->execute(['legacy',42,-2,$bytes,'es',100,100,100]);
            $before=$this->row($pdo,'legacy');
            copy($source.'002_session_conditional_persistence.sql',$dir.'/002_session_conditional_persistence.sql');
            SqliteDatabase::migrate($pdo,$dir);SqliteDatabase::assertReady($pdo);
            $row=$this->row($pdo,'legacy');
            self::assertSame($before,array_intersect_key($row,$before));
            self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D',$row['write_version']);
            self::assertNull($row['signature']);
            $store=new PdoSessionStore($pdo);
            try{$store->load('legacy');self::fail('Legacy graph code invented');}catch(InvalidSessionStateException){}
            self::assertSame($row,$this->row($pdo,'legacy'));
            $store->createIfAbsent($this->snapshot('modern',alias:null));
            self::assertNull($store->load('modern')->state->flowId);
            SqliteDatabase::migrate($pdo,$dir);
            self::assertSame($row,$this->row($pdo,'legacy'));
            self::assertSame(2,(int)$pdo->query('SELECT count(*) FROM schema_migrations')->fetchColumn());
            self::assertSame('ok',$pdo->query('PRAGMA integrity_check')->fetchColumn());
        } finally {
            foreach(glob($dir.'/*')?:[] as $f)unlink($f);
            rmdir($dir);
        }
    }

    public function testAlteredUpdateIsRolledBackAndOriginalVersionRetained():void {
        $p=$this->db();$store=new PdoSessionStore($p);$store->save($this->snapshot());
        $before=$this->row($p);$expected=$store->load('s');
        $p->exec("CREATE TRIGGER altered_update AFTER UPDATE ON execkernel_sessions BEGIN UPDATE execkernel_sessions SET lang='other' WHERE session_id=NEW.session_id; END");
        try{$store->saveIfUnchanged($expected,$this->snapshot(v:2));self::fail('Altered acknowledgement');}
        catch(DependencyFailureException){}
        self::assertSame($before,$this->row($p));
        self::assertSame($expected->writeVersion,$store->load('s')->writeVersion);
    }

    public function testExternalTransactionIsNotACommittedWrite():void {
        $p=$this->db();$store=new PdoSessionStore($p);$p->beginTransaction();
        try {
            try{$store->createIfAbsent($this->snapshot());self::fail('Uncommitted write acknowledged');}catch(DependencyFailureException){}
            self::assertTrue($p->inTransaction());self::assertSame([],$this->row($p));
        } finally {$p->rollBack();}
    }

    public function testSignedAndUnsignedConfigurationsNeverSilentlyDowngrade():void {
        $p=$this->db();$unsigned=new PdoSessionStore($p);
        $unsigned->save($this->snapshot('unsigned'));
        $signed=new PdoSessionStore($p,integrity:new HmacSessionIntegritySigner('synthetic-key'));
        try{$signed->load('unsigned');self::fail('Unsigned loaded under integrity policy');}catch(SessionIntegrityException){}
        $signed->createIfAbsent($this->snapshot('signed'));
        try{$unsigned->load('signed');self::fail('Signed state loaded without verifier');}catch(SessionIntegrityException){}
        $wrong=new PdoSessionStore($p,integrity:new HmacSessionIntegritySigner('other-key'));
        try{$wrong->load('signed');self::fail('Wrong key accepted');}catch(SessionIntegrityException){}
        self::assertSame(1.0,$signed->load('signed')->state->context->get('v'));
        self::assertNotEmpty($this->row($p,'signed')['signature']);
        self::assertNull($this->row($p,'unsigned')['signature']);
    }

    public function testExpiredReadCannotDeleteConcurrentRefresh():void {
        $p=$this->db();$other=new PdoSessionStore($this->db());
        $other->save($this->snapshot(time:100));$ticks=0;
        $clock=static function()use(&$ticks,$other):int {
            ++$ticks;
            if ($ticks===1) $other->save(new SessionSnapshot('s',new SessionState('fixture',-2,new Context(['v'=>2.0]),new History([],[-2]),111,111,111,'1.2.0','1.0',0),'es'));
            return 111;
        };
        $store=new PdoSessionStore($p,ttlSeconds:10,timeProvider:$clock);
        self::assertSame(2.0,$store->load('s')->state->context->get('v'));
        self::assertSame(2.0,$other->load('s')->state->context->get('v'));
    }
}
