<?php
// A stand-in for WHMCS: only the functions the module uses, over SQLite, with the names, parameters
// and results of developers.whmcs.com.

namespace WHMCS\Database {
    final class Capsule
    {
        private static ?\PDO $pdo = null;

        public static function pdo(): \PDO
        {
            if (!self::$pdo) {
                self::$pdo = new \PDO('sqlite:' . getenv('WHMCS_DB'));
                self::$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
                self::$pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);
                self::$pdo->exec('PRAGMA busy_timeout = 5000');
            }
            return self::$pdo;
        }

        public static function table(string $name): Query
        {
            return new Query(self::pdo(), $name);
        }

        public static function schema(): Schema
        {
            return new Schema(self::pdo());
        }

        public static function connection(): Connection
        {
            return new Connection(self::pdo());
        }

        public static function raw(string $sql): Raw
        {
            return new Raw($sql);
        }
    }

    final class Raw
    {
        public function __construct(public string $sql)
        {
        }
    }

    final class Connection
    {
        public function __construct(private \PDO $pdo)
        {
        }

        public function transaction(callable $work): mixed
        {
            $this->pdo->exec('BEGIN IMMEDIATE');
            try {
                $result = $work($this);
                $this->pdo->exec('COMMIT');
                return $result;
            } catch (\Throwable $e) {
                $this->pdo->exec('ROLLBACK');
                throw $e;
            }
        }
    }

    final class Query
    {
        private array $where = [];
        private array $bind = [];

        public function __construct(private \PDO $pdo, private string $table)
        {
        }

        public function where(string $column, mixed $operator, mixed $value = null): self
        {
            [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];
            $this->where[] = "$column $operator ?";
            $this->bind[] = $value;
            return $this;
        }

        public function whereIn(string $column, array $values): self
        {
            $this->where[] = $values ? "$column IN (" . implode(', ', array_fill(0, count($values), '?')) . ')' : '0 = 1';
            array_push($this->bind, ...$values);
            return $this;
        }

        public function get(): array
        {
            return $this->run("SELECT * FROM {$this->table}")->fetchAll();
        }

        public function first(): ?object
        {
            return $this->get()[0] ?? null;
        }

        public function exists(): bool
        {
            return $this->get() !== [];
        }

        public function insert(array $row): bool
        {
            $this->write('INSERT', $row);
            return true;
        }

        public function insertOrIgnore(array $row): int
        {
            return $this->write('INSERT OR IGNORE', $row);
        }

        public function updateOrInsert(array $match, array $row): bool
        {
            foreach ($match as $column => $value) {
                $this->where($column, $value);
            }
            return $this->exists() ? (bool) $this->update($row) : $this->insert($match + $row);
        }

        public function update(array $row): int
        {
            $set = $bind = [];
            foreach ($row as $column => $value) {
                $set[] = "$column = " . ($value instanceof Raw ? str_replace('now()', "datetime('now')", $value->sql) : '?');
                if (!$value instanceof Raw) {
                    $bind[] = $value;
                }
            }
            $this->bind = array_merge($bind, $this->bind);
            return $this->run("UPDATE {$this->table} SET " . implode(', ', $set))->rowCount();
        }

        private function write(string $verb, array $row): int
        {
            $marks = implode(', ', array_fill(0, count($row), '?'));
            $statement = $this->pdo->prepare("$verb INTO {$this->table} (" . implode(', ', array_keys($row)) . ") VALUES ($marks)");
            $statement->execute(array_values($row));
            return $statement->rowCount();
        }

        private function run(string $sql): \PDOStatement
        {
            $statement = $this->pdo->prepare($sql . ($this->where ? ' WHERE ' . implode(' AND ', $this->where) : ''));
            $statement->execute($this->bind);
            return $statement;
        }
    }

    final class Schema
    {
        public function __construct(private \PDO $pdo)
        {
        }

        public function hasTable(string $name): bool
        {
            $found = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
            $found->execute([$name]);
            return (bool) $found->fetch();
        }

        public function create(string $name, callable $define): void
        {
            $table = new Blueprint();
            $define($table);
            $this->pdo->exec("CREATE TABLE $name (" . implode(', ', $table->columns) . ')');
        }
    }

    final class Blueprint
    {
        public array $columns = [];

        public function string(string $name, int $length = 255): self
        {
            $this->columns[] = "$name TEXT NOT NULL";
            return $this;
        }

        public function integer(string $name): self
        {
            $this->columns[] = "$name INTEGER NOT NULL";
            return $this;
        }

        public function primary(): self
        {
            $this->columns[] = array_pop($this->columns) . ' PRIMARY KEY';
            return $this;
        }
    }
}

namespace {
    use WHMCS\Database\Capsule;

    define('WHMCS', true);

    function stub_record(string $kind, array $data): void
    {
        Capsule::table('stub_log')->insert(['kind' => $kind, 'data' => json_encode($data, JSON_UNESCAPED_SLASHES)]);
    }

    function logModuleCall($module, $action, $requestString, $responseData, $processedData = '', $replaceVars = []): void
    {
        stub_record('module', compact('module', 'action', 'requestString', 'responseData', 'processedData', 'replaceVars'));
    }

    function logActivity($message, $clientId = 0): void
    {
        stub_record('activity', compact('message', 'clientId'));
    }

    function localAPI(string $command, array $values = []): array
    {
        return match ($command) {
            'GetConfigurationValue' => ['result' => 'success', 'setting' => $values['setting'], 'value' => getenv('WHMCS_URL')],
            'GetClientsProducts' => stub_products((int) $values['serviceid']),
            'UpdateClientProduct' => stub_update($values),
            'SendEmail' => stub_email($values),
            'DecryptPassword' => ['result' => 'success', 'password' => base64_decode($values['password2'])],
            'GetClientsDetails' => ['result' => 'success', 'client' => json_decode(Capsule::table('stub_clients')->where('id', $values['clientid'])->first()->data, true)],
            default => ['result' => 'error', 'message' => "The stand-in has no $command"],
        };
    }

    function add_hook(string $point, int $priority, callable $work): void
    {
        $GLOBALS['stub_hooks'][$point][] = $work;
    }

    function stub_products(int $id): array
    {
        $row = Capsule::table('tblhosting')->where('id', $id)->first();
        return ['result' => 'success', 'totalresults' => $row ? 1 : 0, 'products' => ['product' => $row ? [[
            'id' => $row->id, 'clientid' => $row->userid, 'serverid' => $row->server, 'status' => $row->domainstatus,
        ]] : []]];
    }

    function stub_update(array $values): array
    {
        $columns = ['status' => 'domainstatus', 'dedicatedip' => 'dedicatedip'];
        $id = $values['serviceid'];
        $change = [];
        foreach ($values['unset'] ?? [] as $name) {
            $change[$columns[$name]] = '';
        }
        foreach (array_diff_key($values, ['serviceid' => 1, 'unset' => 1]) as $name => $value) {
            $change[$columns[$name]] = $value;
        }
        $done = Capsule::table('tblhosting')->where('id', $id)->update($change);
        return $done ? ['result' => 'success', 'serviceid' => $id] : ['result' => 'error', 'message' => 'Service ID Not Found'];
    }

    function stub_email(array $values): array
    {
        if (getenv('WHMCS_MAIL_BROKEN_FLAG') && file_exists(getenv('WHMCS_MAIL_BROKEN_FLAG'))) {
            return ['result' => 'error', 'message' => 'Sending Failed. Please see documentation.'];
        }
        $values['customvars'] = unserialize(base64_decode($values['customvars'] ?? base64_encode(serialize([]))), ['allowed_classes' => false]);
        stub_record('email', $values);
        return ['result' => 'success'];
    }
}
