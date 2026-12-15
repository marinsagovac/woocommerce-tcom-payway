<?php
// Run with php tests/callback.php. No network or WordPress installation required.
if (PHP_SAPI !== 'cli') {
    exit;
}

class WC_Payment_Gateway {
    public function is_available() { return true; }
    public function get_return_url($order) { return 'https://example.test/'; }
}

require dirname(__DIR__) . '/classes/class-wc-tpayway.php';

function check($condition, $case) {
    if (!$condition) {
        throw new RuntimeException($case);
    }
}

function has_filter($name) { return $GLOBALS['configured']; }
function apply_filters($name, $default, $fields, $order, $gateway) {
    check($name === 'tpayway_expected_response_signature' && !isset($fields['Signature']), 'filter contract');
    // Synthetic test protocol only.
    return hash_hmac('sha512', json_encode($fields), $gateway->acq_id);
}
function get_option($name) { return false; }
function wp_unslash($fields) { return $fields; }
function esc_attr($value) { return htmlspecialchars($value); }
function esc_url($value) { return $value; }
function esc_attr__($value) { return $value; }
function esc_html__($value) { return $value; }
function esc_html($value) { return $value; }
function wc_get_order($id) { return $id === '42' ? $GLOBALS['order'] : false; }

$wpdb = new class {
    public $prefix = 'wp_';
    function prepare($sql, $id) { return $sql; }
    function get_var($sql) { return 0; }
    function insert() {}
};
$order = new class {
    public $paid = false;
    public $method = 'WC_TPAYWAY';
    public $total = '10.05';
    public $meta = [];
    function get_id() { return 42; }
    function get_currency() { return 'EUR'; }
    function get_total() { return $this->total; }
    function get_payment_method() { return $this->method; }
    function is_paid() { return $this->paid; }
    function needs_payment() { return !$this->paid; }
    function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    function save_meta_data() {}
    function get_meta($key) { return $this->meta[$key] ?? ''; }
    function payment_complete() { throw new LogicException('payment_complete'); }
    function __call($name, $args) {
        check(strpos($name, 'get_billing_') === 0 || $name === 'get_cancel_order_url', $name);
        return 'HR';
    }
};

$gateway = (new ReflectionClass(WC_TPAYWAY::class))->newInstanceWithoutConstructor();
$gateway->id = 'WC_TPAYWAY';
$gateway->shop_id = '123';
$gateway->acq_id = 'dummy-secret';
$gateway->pg_domain = 'test';
$gateway->api_version = '2.0';
$configured = false;
check(!$gateway->is_available() && $gateway->generate_ipg_form('42') === '', 'missing verifier');
$configured = true;
$form = $gateway->generate_ipg_form('42');
$public = hash('sha512', '123dummy-secret42dummy-secret1005dummy-secret');
check(strpos($form, $public) !== false && strpos($form, 'dummy-secret') === false, 'checkout secrecy');

$_SERVER['REQUEST_METHOD'] = 'POST';
$fields = ['ShoppingCartID'=>'42', 'Success'=>'1', 'Amount'=>'10,05', 'ApprovalCode'=>'000123'];
$valid = $fields + ['Signature'=>hash_hmac('sha512', json_encode($fields), $gateway->acq_id)];
foreach ([
    ['Signature'=>'x'], ['Signature'=>$public], ['Signature'=>[]], ['ShoppingCartID'=>'43'],
    ['Success'=>'0'], ['Success'=>'0', 'ResponseCode'=>'15'], ['Success'=>'1x'],
    ['ApprovalCode'=>''], ['ApprovalCode'=>'123'], ['Amount'=>'0.01'], ['Amount'=>'1005'],
] as $change) {
    $_POST = $change + $valid;
    $gateway->check_tcompayway_response();
}
$_POST = $valid;
unset($_POST['Signature']);
$gateway->check_tcompayway_response();
$_POST = $valid;
$order->paid = true;
$gateway->check_tcompayway_response();
$order->paid = false;
$order->method = 'other';
$gateway->check_tcompayway_response();
$order->method = $gateway->id;
$order->total = '15.00';
$gateway->check_tcompayway_response();
$order->total = '10.05';
$underpayment = ['Amount'=>'0.01'] + $fields;
$_POST = $underpayment + ['Signature'=>hash_hmac('sha512', json_encode($underpayment), $gateway->acq_id)];
$gateway->check_tcompayway_response();
$_POST = $valid;
try {
    $gateway->check_tcompayway_response();
    throw new RuntimeException('Expected payment_complete');
} catch (LogicException $exception) {
    check($exception->getMessage() === 'payment_complete', 'verified payment');
}
echo "Callback tests passed.\n";
