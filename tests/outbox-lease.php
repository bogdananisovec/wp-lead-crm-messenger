<?php
// Exercise the actual conditional SQL using an isolated in-memory database.
require __DIR__ . '/../src/Outbox.php';
define('ARRAY_A', 1);
function wp_generate_uuid4() { return bin2hex(random_bytes(16)); }
function wp_json_encode($value, $flags) { return json_encode($value, $flags); }
function check($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
$wpdb = new class extends SQLite3 {
    public $prefix = 'wp_';
    public $reassign = false;
    function __construct() { parent::__construct(':memory:'); }
    function prepare($sql, ...$args): SQLite3Stmt|false {
        $stmt = parent::prepare(str_replace('%s', '?', $sql));
        foreach ($args as $i => $arg) $stmt->bindValue($i + 1, $arg);
        return $stmt;
    }
    function get_row($stmt) { return $stmt->execute()->fetchArray(SQLITE3_ASSOC); }
    function update($table, $values, $where) {
        if ($this->reassign) $this->exec("UPDATE $table SET lease_id='next'");
        $set = implode('=?, ', array_keys($values)) . '=?';
        $filter = implode('=? AND ', array_keys($where)) . '=?';
        $stmt = parent::prepare("UPDATE $table SET $set WHERE $filter");
        foreach (array_merge(array_values($values), array_values($where)) as $i => $arg) {
            $stmt->bindValue($i + 1, $arg);
        }
        $stmt->execute();
        return $this->changes();
    }
};
$wpdb->exec("CREATE TABLE wp_lead_crm_outbox (id INTEGER, uuid, status, lease_id, lease_until, updated_at,
    attempts INTEGER, payload, context, last_error, available_at)");
$wpdb->exec("INSERT INTO wp_lead_crm_outbox VALUES (1,'job','leased','worker','2099-01-01',NULL,0,'{}','{}',NULL,NULL)");
$adapter = $wpdb;
$wpdb = new class($adapter) {
    public $prefix = 'wp_';
    public function __construct(private $db) {}
    function __call($method, $args) { return $this->db->$method(...$args); }
    function query($stmt) { $stmt->execute(); return $this->db->changes(); }
};
$queue = new LeadCRM\Outbox();
$claim = $queue->claim_result('job', 'worker');
check($claim && !$queue->claim_result('job', 'worker'), 'one winner for two callbacks');
$adapter->reassign = true;
check(!$queue->acknowledge('job', $claim, true), 'stale success cannot overwrite newer lease');
$adapter->reassign = false;
$claim = $queue->claim_result('job', 'next');
$adapter->reassign = true;
check(!$queue->acknowledge('job', $claim, false), 'stale failure cannot schedule retry');
$adapter->reassign = false;
$claim = $queue->claim_result('job', 'next');
check($queue->acknowledge('job', $claim, true), 'current callback completes');
check($queue->get('job')['status'] === 'done', 'persisted success');
$adapter->exec("UPDATE wp_lead_crm_outbox SET status='leased', lease_id='old', lease_until='2001-01-01'");
check(!$queue->claim_result('job', 'old'), 'expired callback rejected');
