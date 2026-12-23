<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
use RuntimeException, WDB, Config, Crypt, PDO;
defined('CORE_FOLDER') or exit;

class Store
{
    public const SCHEMA=1;
    private static bool $ready=false;
    private static function table(): string {return WDB::getPrefix().'wls_records';}
    private static function db(): PDO {return WDB::PDO()->pdo;}

    public static function install(): void
    {
        if (self::$ready) return;
        $table=self::table();
        if (!WDB::hasTable($table)) {
            self::db()->exec("CREATE TABLE IF NOT EXISTS $table (
                scope VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                code VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                payload MEDIUMTEXT NOT NULL,
                changed TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
                PRIMARY KEY (scope,code), KEY recent (scope,changed)
            ) ENGINE=InnoDB");
        }
        self::$ready=true;
        try {
            $schema=new self('schema');
            $installed=(int)$schema->get('version',0);
            if ($installed>self::SCHEMA) throw new RuntimeException('Unsupported WLS schema.');
            if (!$installed) $schema->put('version',self::SCHEMA);
        } catch (\Throwable $error) {
            self::$ready=false;
            throw $error;
        }
    }

    /** Check the existing table after a file swap even when this process already ran install(). */
    public static function verifySchema(): bool
    {
        $q=self::db()->prepare('SELECT payload,changed FROM '.self::table().' WHERE scope=? AND code=?');
        if (!$q || !$q->execute(['schema','version'])) return false;
        $payload=$q->fetchColumn();
        return $payload!==false && (new self('schema'))->unpack($payload)===self::SCHEMA;
    }

    public function __construct(private readonly string $scope)
    {
        if ($scope==='' || strlen($scope)>80) throw new RuntimeException('Invalid WLS scope.');
        self::install();
    }

    private function secret(): string
    {
        $key=Config::get('crypt/user');
        if (!$key) throw new RuntimeException('WISECP key unavailable.');
        return $key;
    }

    public function get(string $key,mixed $default=null): mixed
    {
        $q=self::db()->prepare('SELECT payload FROM '.self::table().' WHERE scope=? AND code=?');
        $q->execute([$this->scope,$key]);
        $value=$q->fetchColumn();
        return $value===false ? $default : $this->unpack($value);
    }

    private function unpack(string $value): mixed
    {
        return json_decode((string)Crypt::decode($value,$this->secret()),true,512,JSON_THROW_ON_ERROR);
    }

    public function put(string $key,mixed $value): void
    {
        if (!preg_match('/^[!-~]{1,191}$/D',$key)) throw new RuntimeException('Invalid WLS key.');
        $payload=Crypt::encode(json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$this->secret());
        if (!$payload) throw new RuntimeException('Could not seal WLS record.');
        $q=self::db()->prepare('INSERT INTO '.self::table().' (scope,code,payload) VALUES(?,?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)');
        if (!$q->execute([$this->scope,$key,$payload])) throw new RuntimeException('Could not write WLS record.');
    }

    public function delete(string $key): void
    {
        self::db()->prepare('DELETE FROM '.self::table().' WHERE scope=? AND code=?')->execute([$this->scope,$key]);
    }

    public function entries(string $prefix,int $limit=100): array
    {
        $q=self::db()->prepare('SELECT code,payload FROM '.self::table().' WHERE scope=? AND code LIKE ? ORDER BY changed DESC LIMIT '.max(1,min($limit,5000)));
        $q->execute([$this->scope,addcslashes($prefix,'_%\\').'%']);
        $out=[];
        while ($row=$q->fetch(PDO::FETCH_ASSOC)) $out[$row['code']]=$this->unpack($row['payload']);
        return $out;
    }

    /** Bound retention of unused API sessions, menu hints and VM task receipts. Preserve financial and ownership records. */
    public static function purgeReceipts(): void
    {
        if (!self::$ready && !WDB::hasTable(self::table())) return;
        self::install();
        $query=self::db()->prepare('DELETE FROM '.self::table().' WHERE code LIKE ? AND code REGEXP ? '
            .'AND changed < DATE_SUB(NOW(), INTERVAL 25 HOUR) LIMIT 200');
        $query->execute(['pve.%','^pve[.][a-f0-9]{64}[.]task[.][a-f0-9]{32}$']);
        $query->execute(['session.%','^session[.][1-9][0-9]*$']);
        $query->execute(['menu.%','^menu[.][1-9][0-9]*[.][a-f0-9]{64}$']);
    }

    /** Connection-scoped advisory lock, no open transaction during API calls. */
    public function locked(string $key,callable $callback): mixed
    {
        $lock=hash('sha256',self::table().':'.$this->scope.':'.$key);
        $db=self::db();
        $q=$db->prepare('SELECT GET_LOCK(?, 2)');
        $q->execute([$lock]);
        if ((int)$q->fetchColumn()!==1) throw new RuntimeException('WLS operation in progress.');
        try {return $callback();}
        finally {
            try {$db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);}
            catch (\Throwable) {}
        }
    }
}
