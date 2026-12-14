<?php

/**
 * Bootstrap dos testes unitários: não precisa de WordPress nem do Leaky Paywall.
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');

ini_set('error_log', sys_get_temp_dir() . '/lpps-tests.log');

// ---------- Excepções que simulam wp_send_json() e wp_die() (que fazem exit) ----------
class LPPS_Json extends Exception
{
    public $data;
    public $status;

    public function __construct($data, $status)
    {
        parent::__construct('json');
        $this->data = $data;
        $this->status = $status;
    }
}

class LPPS_Die extends Exception
{
    public $status;

    public function __construct($message, $status)
    {
        parent::__construct((string)$message);
        $this->status = $status;
    }
}

// ---------- Simula php://input (o webhook lê o corpo com file_get_contents) ----------
class LPPS_Php_Input_Stream
{
    public static $body = '';
    public $context;
    private $pos = 0;

    public function stream_open($path, $mode, $options, &$opened_path)
    {
        $this->pos = 0;
        return true;
    }

    public function stream_read($count)
    {
        $chunk = substr(self::$body, $this->pos, $count);
        $this->pos += strlen($chunk);
        return $chunk;
    }

    public function stream_eof()
    {
        return $this->pos >= strlen(self::$body);
    }

    public function stream_stat()
    {
        return array();
    }

    public function stream_set_option($option, $arg1, $arg2)
    {
        return false;
    }

    public function stream_close()
    {
    }
}

// ---------- WordPress ----------
class WP_Error
{
    public $code;
    public $message;
    public $data;

    public function __construct($code = '', $message = '', $data = '')
    {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code()
    {
        return $this->code;
    }

    public function get_error_message()
    {
        return $this->message;
    }
}

/** wpdb em memória: só o que o plugin usa (bloqueio e tabela de contactos). */
class LPPS_Fake_Wpdb
{
    public $prefix = 'wp_';
    public $options = 'wp_options';

    public function get_charset_collate()
    {
        return '';
    }

    public function prepare($query, ...$args)
    {
        return $query . '||' . json_encode($args);
    }

    private function args($sql)
    {
        return json_decode(substr($sql, strpos($sql, '||') + 2), true);
    }

    public function get_var($sql)
    {
        $a = $this->args($sql);
        return $GLOBALS['lpps_options'][$a[0]] ?? null;
    }

    public function get_row($sql, $output = null)
    {
        $a = $this->args($sql);
        return $GLOBALS['lpps_contacts'][$a[0]] ?? null;
    }

    public function query($sql)
    {
        $a = $this->args($sql); // [ agora, nome, antigo ]
        $GLOBALS['lpps_options'][$a[1]] = $a[0];
        return 1;
    }

    public function replace($table, $data, $format = null)
    {
        $GLOBALS['lpps_contacts'][$data['email']] = $data;
        return 1;
    }

    public function delete($table, $where, $format = null)
    {
        unset($GLOBALS['lpps_contacts'][$where['email']]);
        return 1;
    }
}

function add_filter()
{
}

function add_action()
{
}

function register_activation_hook()
{
}

function esc_html__($text, $domain = 'default')
{
    return $text;
}

function esc_html_e($text, $domain = 'default')
{
    echo $text;
}

function sanitize_text_field($s)
{
    return trim(strip_tags((string)$s));
}

function wp_unslash($v)
{
    return $v;
}

function wp_json_encode($data)
{
    return json_encode($data);
}

function is_wp_error($thing)
{
    return $thing instanceof WP_Error;
}

function is_email($email)
{
    return (bool)filter_var($email, FILTER_VALIDATE_EMAIL);
}

function home_url($path = '')
{
    return 'https://example.test' . $path;
}

function wp_generate_password($length = 12, $special = true)
{
    return substr(str_repeat('abcdef0123456789', 4), 0, $length);
}

function current_time($type, $gmt = 0)
{
    return gmdate('Y-m-d H:i:s');
}

function wp_cache_delete()
{
}

function wp_send_json($data, $status = 200)
{
    throw new LPPS_Json($data, $status);
}

function wp_die($message = '', $title = '', $args = array())
{
    throw new LPPS_Die($message, $args['response'] ?? 0);
}

function apply_filters($tag, $value)
{
    return $value;
}

function do_action($tag, ...$args)
{
    $GLOBALS['lpps_actions'][] = array($tag, $args);
}

function add_query_arg($key, $value = null, $url = null)
{
    if (is_array($key)) {
        $args = $key;
        $url = $value;
    } else {
        $args = array($key => $value);
    }
    return $url . (false === strpos($url, '?') ? '?' : '&') . http_build_query($args);
}

function wp_remote_request($url, $args = array())
{
    $GLOBALS['lpps_http_calls'][] = array('url' => $url, 'args' => $args);
    return call_user_func($GLOBALS['lpps_http'], $url, $args);
}

function wp_remote_retrieve_response_code($r)
{
    return $r['code'] ?? 0;
}

function wp_remote_retrieve_body($r)
{
    return $r['body'] ?? '';
}

// Opções, utilizadores, meta e posts em memória.
function get_option($key, $default = false)
{
    return $GLOBALS['lpps_options'][$key] ?? $default;
}

function update_option($key, $value, $autoload = null)
{
    $GLOBALS['lpps_options'][$key] = $value;
    return true;
}

function add_option($key, $value = '', $deprecated = '', $autoload = 'yes')
{
    if (array_key_exists($key, $GLOBALS['lpps_options'])) {
        return false;
    }
    $GLOBALS['lpps_options'][$key] = $value;
    return true;
}

function delete_option($key)
{
    unset($GLOBALS['lpps_options'][$key]);
    return true;
}

function get_user_by($field, $value)
{
    foreach ($GLOBALS['lpps_users'] as $u) {
        if ('email' === $field && strtolower($u->user_email) === strtolower($value)) {
            return $u;
        }
    }
    return false;
}

function get_userdata($id)
{
    return $GLOBALS['lpps_users'][$id] ?? false;
}

function get_user_meta($id, $key, $single = false)
{
    return $GLOBALS['lpps_user_meta'][$id][$key] ?? '';
}

function update_user_meta($id, $key, $value)
{
    $GLOBALS['lpps_user_meta'][$id][$key] = $value;
    return true;
}

function get_posts($args)
{
    $ids = array();
    foreach ($GLOBALS['lpps_posts'] as $id => $post) {
        if (($post['meta'][$args['meta_key']] ?? null) === $args['meta_value']) {
            $ids[] = $id;
        }
    }
    return $ids;
}

function wp_insert_post($postarr, $wp_error = false)
{
    $id = 1000 + count($GLOBALS['lpps_posts']) + 1;
    $GLOBALS['lpps_posts'][$id] = array('post' => $postarr, 'meta' => $postarr['meta_input'] ?? array());
    return $id;
}

// ---------- Leaky Paywall ----------
function get_leaky_paywall_settings()
{
    return $GLOBALS['lpps_settings'];
}

function leaky_paywall_new_subscriber($a, $email, $pid, $meta)
{
    $GLOBALS['lpps_calls'][] = array('new', $email, $pid, $meta);
    if (!empty($GLOBALS['lpps_fail_activation'])) {
        return 0;
    }
    $id = 100 + count($GLOBALS['lpps_users']) + 1;
    $GLOBALS['lpps_users'][$id] = (object)array('ID' => $id, 'user_login' => $email, 'user_email' => $email);
    return $id;
}

function leaky_paywall_update_subscriber($a, $email, $pid, $meta)
{
    $GLOBALS['lpps_calls'][] = array('update', $email, $pid, $meta);
    $u = get_user_by('email', $email);
    return $u ? $u->ID : 0;
}

/** Base do gateway do Leaky Paywall (só o que o plugin estende). */
class Leaky_Paywall_Payment_Gateway
{
    public $supports = array();
    public $currency;
    public $amount;
    public $email;
    public $level_id;
    public $level_name;
    public $length;
    public $length_unit;
    public $first_name;
    public $last_name;

    public function __construct()
    {
        $this->init();
    }

    public function init()
    {
    }

    public function fields($level_id = null)
    {
    }

    public function validate_fields()
    {
    }

    public function scripts()
    {
    }

    public function process_signup()
    {
    }

    public function process_webhooks()
    {
    }
}

/** Repõe o estado em memória entre testes. */
function lpps_test_reset()
{
    $GLOBALS['lpps_options'] = array();
    $GLOBALS['lpps_users'] = array();
    $GLOBALS['lpps_user_meta'] = array();
    $GLOBALS['lpps_posts'] = array();
    $GLOBALS['lpps_actions'] = array();
    $GLOBALS['lpps_calls'] = array();
    $GLOBALS['lpps_contacts'] = array();
    $GLOBALS['lpps_http_calls'] = array();
    $GLOBALS['lpps_fail_activation'] = false;
    $GLOBALS['lpps_settings'] = array(
        'paysuite_token' => 'tok',
        'paysuite_webhook_secret' => 'segredo',
    );
    $_GET = array();
    unset($_SERVER['HTTP_X_SIGNATURE']);
}

$GLOBALS['wpdb'] = new LPPS_Fake_Wpdb();
lpps_test_reset();

// O plugin é carregado depois dos stubs (define o gateway ao carregar).
require_once dirname(__DIR__) . '/leaky-paywall-paysuite.php';