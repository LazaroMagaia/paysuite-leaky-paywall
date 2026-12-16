<?php
/**
 * Plugin Name:       PaySuite for Leaky Paywall
 * Plugin URI:        https://github.com/LazaroMagaia/paysuite-leaky-paywall
 * Description:       Aceite pagamentos via PaySuite (M-Pesa, e-Mola, cartão) no Leaky Paywall. Pagamentos únicos em MZN; o subscritor só é ativado depois de o PaySuite confirmar o pagamento por webhook.
 * Version:           0.3.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  leaky-paywall
 * Author:            PaySuite
 * Author URI:        https://paysuite.tech
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lpps
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'LPPS_API_BASE', 'https://paysuite.tech/api/v1' );

/* -------------------------------------------------------------------------
 * 1. Registar o gateway na lista do Leaky Paywall
 * ---------------------------------------------------------------------- */
add_filter( 'leaky_paywall_payment_gateways', function ( $gateways ) {
    lpps_define_gateway_class();
    $gateways['paysuite'] = array(
            'label'       => 'PaySuite (M-Pesa / e-Mola / Cartão)',
            'admin_label' => 'PaySuite',
            'class'       => 'Leaky_Paywall_Payment_Gateway_Paysuite',
    );
    return $gateways;
}, 10, 1 );

add_filter( 'leaky_paywall_translate_payment_gateway_slug_to_name', function ( $return, $slug ) {
    return 'paysuite' === $slug ? 'PaySuite' : $return;
}, 10, 2 );

/* -------------------------------------------------------------------------
 * 2. Definições (Leaky Paywall > Settings > Payments)
 * ---------------------------------------------------------------------- */
function lpps_render_settings( $settings ) {
    static $printed = false;
    if ( $printed ) {
        return;
    }
    $printed = true;
    $enabled = ! empty( $settings['payment_gateway'] ) && in_array( 'paysuite', (array) $settings['payment_gateway'], true );
    $token   = isset( $settings['paysuite_token'] ) ? $settings['paysuite_token'] : '';
    $secret  = isset( $settings['paysuite_webhook_secret'] ) ? $settings['paysuite_webhook_secret'] : '';
    ?>
    <h3><?php esc_html_e( 'PaySuite', 'lpps' ); ?></h3>
    <?php if ( ! $enabled ) : ?>
        <p class="description"><?php esc_html_e( 'Para o PaySuite aparecer no formulário, marca-o em "Payment Gateways" acima e guarda.', 'lpps' ); ?></p>
    <?php endif; ?>
    <table class="form-table">
        <tr>
            <th><label for="paysuite_token"><?php esc_html_e( 'Token da API', 'lpps' ); ?></label></th>
            <td>
                <input type="password" id="paysuite_token" class="regular-text" name="paysuite_token" value="<?php echo esc_attr( $token ); ?>" autocomplete="off" />
                <p class="description"><?php esc_html_e( 'Alternativa: define PAYSUITE_TOKEN no wp-config.php.', 'lpps' ); ?></p>
            </td>
        </tr>
        <tr>
            <th><label for="paysuite_webhook_secret"><?php esc_html_e( 'Segredo do webhook', 'lpps' ); ?></label></th>
            <td>
                <input type="password" id="paysuite_webhook_secret" class="regular-text" name="paysuite_webhook_secret" value="<?php echo esc_attr( $secret ); ?>" autocomplete="off" />
                <p class="description"><?php esc_html_e( 'Alternativa: define PAYSUITE_WEBHOOK_SECRET no wp-config.php.', 'lpps' ); ?></p>
            </td>
        </tr>
        <tr>
            <th><?php esc_html_e( 'URL do webhook', 'lpps' ); ?></th>
            <td>
                <code><?php echo esc_html( home_url( '/?listener=paysuite' ) ); ?></code>
                <p class="description"><?php esc_html_e( 'Este URL é enviado em cada pagamento. Configura-o também no painel PaySuite, se pedir um webhook global.', 'lpps' ); ?></p>
            </td>
        </tr>
    </table>
    <?php
}
add_action( 'leaky_paywall_after_enabled_gateways', 'lpps_render_settings', 15, 1 );
add_action( 'leaky_paywall_after_payments_settings', 'lpps_render_settings', 15, 1 );

add_filter( 'leaky_paywall_update_settings_settings', function ( $settings ) {
    // phpcs:disable WordPress.Security.NonceVerification
    if ( isset( $_POST['paysuite_token'] ) ) {
        $settings['paysuite_token'] = sanitize_text_field( wp_unslash( $_POST['paysuite_token'] ) );
    }
    if ( isset( $_POST['paysuite_webhook_secret'] ) ) {
        $settings['paysuite_webhook_secret'] = sanitize_text_field( wp_unslash( $_POST['paysuite_webhook_secret'] ) );
    }
    // phpcs:enable
    return $settings;
}, 10, 1 );

/* -------------------------------------------------------------------------
 * 3. Classe do gateway
 * ---------------------------------------------------------------------- */
add_action( 'plugins_loaded', 'lpps_define_gateway_class', 99 );
add_action( 'init', 'lpps_define_gateway_class', 0 );

function lpps_define_gateway_class() {
    if ( ! class_exists( 'Leaky_Paywall_Payment_Gateway' ) ) {
        return false;
    }
    if ( class_exists( 'Leaky_Paywall_Payment_Gateway_Paysuite', false ) ) {
        return true;
    }

    class Leaky_Paywall_Payment_Gateway_Paysuite extends Leaky_Paywall_Payment_Gateway {

        private $token          = '';
        private $webhook_secret = '';

        public function init( ...$args ) {
            $settings = get_leaky_paywall_settings();

            $this->supports[] = 'one-time';

            $this->token = defined( 'PAYSUITE_TOKEN' )
                    ? PAYSUITE_TOKEN
                    : trim( isset( $settings['paysuite_token'] ) ? $settings['paysuite_token'] : '' );

            $this->webhook_secret = defined( 'PAYSUITE_WEBHOOK_SECRET' )
                    ? PAYSUITE_WEBHOOK_SECRET
                    : trim( isset( $settings['paysuite_webhook_secret'] ) ? $settings['paysuite_webhook_secret'] : '' );
        }

        public function fields( $level_id = null ) {
            ob_start();
            ?>
            <div class="leaky-paywall-paysuite-fields">
                <p class="description"><?php esc_html_e( 'Vais ser redireccionado para a página segura do PaySuite, onde escolhes M-Pesa, e-Mola ou cartão.', 'lpps' ); ?></p>
            </div>
            <?php
            return ob_get_clean();
        }

        public function validate_fields( ...$args ) {}

        public function scripts( ...$args ) {}

        /**
         * Submissão do formulário: cria o pagamento no PaySuite e redirecciona.
         * O subscritor só é activado quando o webhook confirmar o pagamento.
         */
        public function process_signup( ...$args ) {
            $settings = get_leaky_paywall_settings();

            if ( '' === $this->token ) {
                wp_die( esc_html__( 'PaySuite não está configurado.', 'lpps' ), '', array( 'response' => 500 ) );
            }

            if ( 'MZN' !== strtoupper( (string) $this->currency ) ) {
                wp_die( esc_html__( 'O PaySuite só aceita pagamentos em MZN.', 'lpps' ), '', array( 'response' => 400 ) );
            }

            $amount = (float) $this->amount;
            if ( $amount < 10 || $amount > 1000000 ) {
                wp_die( esc_html__( 'Valor fora dos limites do PaySuite (10 a 1.000.000 MZN).', 'lpps' ), '', array( 'response' => 400 ) );
            }

            $contact_name = trim( (string) ( isset( $this->first_name ) ? $this->first_name : '' ) . ' ' . (string) ( isset( $this->last_name ) ? $this->last_name : '' ) );
            if ( '' === $contact_name ) {
                $contact_name = trim( sanitize_text_field( wp_unslash( ( isset( $_POST['first_name'] ) ? $_POST['first_name'] : '' ) . ' ' . ( isset( $_POST['last_name'] ) ? $_POST['last_name'] : '' ) ) ) ); // phpcs:ignore WordPress.Security
            }
            if ( '' === $contact_name ) {
                $contact_name = strstr( (string) $this->email, '@', true ) ?: (string) $this->email;
            }
            $contact_id = lpps_resolve_contact( $this->token, (string) $this->email, $contact_name );
            if ( is_wp_error( $contact_id ) ) {
                lpps_log( 'Falha ao resolver contacto: ' . $contact_id->get_error_message() );
                wp_die( esc_html__( 'Não foi possível iniciar o pagamento (contacto). Tenta novamente.', 'lpps' ), '', array( 'response' => 502 ) );
            }

            $level     = lpps_get_level( $this->level_id );
            $reference = 'LP' . $this->level_id . 'x' . strtolower( wp_generate_password( 14, false ) ); // máx. 50 caracteres

            update_option(
                    'lpps_order_' . $reference,
                    array(
                            'status'      => 'pending',
                            'contact_id'  => $contact_id,
                            'email'       => $this->email,
                            'first_name'  => isset( $this->first_name ) ? (string) $this->first_name : '',
                            'last_name'   => isset( $this->last_name ) ? (string) $this->last_name : '',
                            'level_id'    => $this->level_id,
                            'level_name'  => $this->level_name,
                            'amount'      => $amount,
                            'currency'    => strtoupper( (string) $this->currency ),
                            'length'      => $this->length,
                            'length_unit' => $this->length_unit,
                            'site'        => ! empty( $level['site'] ) ? $level['site'] : '',
                            'created'     => time(),
                    ),
                    false
            );

            $return_url = home_url( '/' );
            foreach ( array( 'page_for_after_subscribe', 'page_for_profile', 'page_for_subscription' ) as $key ) {
                if ( ! empty( $settings[ $key ] ) ) {
                    $return_url = get_page_link( $settings[ $key ] );
                    break;
                }
            }
            $return_url = add_query_arg( 'paysuite', 'return', $return_url );

            $payload = array(
                    'amount'      => $amount,
                    'reference'   => $reference,
                    'description' => mb_substr( (string) $this->level_name, 0, 125 ),
                    'contact_id'  => $contact_id,
                    'return_url'  => $return_url,
                    'webhook_url' => home_url( '/?listener=paysuite' ),
            );

            $checkout_url = '';
            $res          = array( 'code' => 0, 'body' => null, 'raw' => '', 'error' => '' );

            for ( $try = 0; $try < 2; $try++ ) {
                $res = lpps_api( $this->token, 'POST', '/payments', $payload );

                $checkout_url = isset( $res['body']['data']['checkout_url'] ) ? $res['body']['data']['checkout_url'] : '';
                $ok           = '' !== $checkout_url && ( ! isset( $res['body']['status'] ) || 'success' === $res['body']['status'] );
                if ( $ok ) {
                    break;
                }
                $checkout_url = '';

                if ( 0 === $try && in_array( (int) $res['code'], array( 404, 422 ), true ) ) {
                    lpps_contact_delete_local( (string) $this->email );
                    $new_id = lpps_resolve_contact( $this->token, (string) $this->email, $contact_name, true );
                    if ( is_wp_error( $new_id ) || $new_id === $contact_id ) {
                        break;
                    }
                    $contact_id            = $new_id;
                    $payload['contact_id'] = $new_id;
                    continue;
                }
                break;
            }

            if ( '' === $checkout_url ) {
                lpps_log( 'Falha ao criar pagamento (HTTP ' . $res['code'] . '): ' . ( $res['error'] ? $res['error'] : $res['raw'] ) );
                delete_option( 'lpps_order_' . $reference );
                wp_die( esc_html__( 'Não foi possível iniciar o pagamento. Tenta novamente.', 'lpps' ), '', array( 'response' => 502 ) );
            }

            $order_saved = get_option( 'lpps_order_' . $reference );
            if ( is_array( $order_saved ) && ( empty( $order_saved['contact_id'] ) || $order_saved['contact_id'] !== $contact_id ) ) {
                $order_saved['contact_id'] = $contact_id;
                update_option( 'lpps_order_' . $reference, $order_saved, false );
            }

            wp_redirect( $checkout_url ); // phpcs:ignore WordPress.Security.SafeRedirect
            exit;
        }

        /** Webhook: https://teusite/?listener=paysuite */
        public function process_webhooks( ...$args ) {
            if ( ! isset( $_GET['listener'] ) || 'paysuite' !== strtolower( sanitize_text_field( wp_unslash( $_GET['listener'] ) ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
                return;
            }

            $raw = file_get_contents( 'php://input' );
            $sig = isset( $_SERVER['HTTP_X_SIGNATURE'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SIGNATURE'] ) ) ) ) : '';

            if ( '' === $this->webhook_secret || '' === $sig ) {
                wp_send_json( array( 'received' => false, 'error' => 'missing_signature' ), 401 );
            }

            $expected = hash_hmac( 'sha256', $raw, $this->webhook_secret );
            if ( ! hash_equals( $expected, $sig ) ) {
                wp_send_json( array( 'received' => false, 'error' => 'invalid_signature' ), 401 );
            }

            $evt = json_decode( $raw, true );
            if ( ! is_array( $evt ) ) {
                wp_send_json( array( 'received' => false, 'error' => 'invalid_payload' ), 400 );
            }

            lpps_log( 'Webhook recebido: ' . $raw );

            $type = strtolower( (string) ( isset( $evt['event'] ) ? $evt['event'] : ( isset( $evt['type'] ) ? $evt['type'] : '' ) ) );
            $data = isset( $evt['data'] ) && is_array( $evt['data'] ) ? $evt['data'] : array();
            $ref  = isset( $data['reference'] ) ? sanitize_text_field( $data['reference'] ) : '';
            $pid  = isset( $data['id'] ) ? sanitize_text_field( $data['id'] ) : '';

            // Só referências geradas por este plugin.
            if ( '' === $ref || 0 !== strpos( $ref, 'LP' ) ) {
                wp_send_json( array( 'received' => true ), 200 );
            }

            // Bloqueio atómico por referência: fecha a janela de corrida entre webhooks simultâneos.
            if ( ! lpps_lock_acquire( $ref ) ) {
                // Outro pedido está a processar a mesma referência: 409 faz o PaySuite tentar de novo
                // (nessa altura o estado já será 'paid' e responde duplicate).
                wp_send_json( array( 'received' => false, 'error' => 'processing' ), 409 );
            }

            // Lê o pedido DEPOIS de obter o bloqueio (evita ler estado desactualizado).
            wp_cache_delete( 'lpps_order_' . $ref, 'options' );
            wp_cache_delete( 'alloptions', 'options' );
            $order = get_option( 'lpps_order_' . $ref );

            if ( ! is_array( $order ) ) {
                lpps_lock_release( $ref );
                wp_send_json( array( 'received' => true ), 200 );
            }

            $is_success = false !== strpos( $type, 'success' ) || false !== strpos( $type, 'paid' ) || false !== strpos( $type, 'completed' );
            $is_failure = ! $is_success && ( false !== strpos( $type, 'fail' ) || false !== strpos( $type, 'cancel' ) || false !== strpos( $type, 'expire' ) );

            // Falhado/cancelado: regista, não toca no subscritor. Nunca "despromove" um pedido já pago.
            if ( ! $is_success ) {
                if ( $is_failure && 'paid' !== $order['status'] ) {
                    $order['status']      = 'failed';
                    $order['failed_at']   = time();
                    $order['fail_reason'] = isset( $data['error'] ) ? sanitize_text_field( is_scalar( $data['error'] ) ? (string) $data['error'] : wp_json_encode( $data['error'] ) ) : $type;
                    update_option( 'lpps_order_' . $ref, $order, false );
                    lpps_log( 'Pagamento ' . $ref . ' não concluído: ' . $type );
                }
                lpps_lock_release( $ref );
                wp_send_json( array( 'received' => true ), 200 );
            }

            // Idempotência (agora protegida pelo bloqueio).
            if ( 'paid' === $order['status'] ) {
                lpps_lock_release( $ref );
                wp_send_json( array( 'received' => true, 'duplicate' => true ), 200 );
            }

            // O pedido tem de estar em MZN. O webhook do PaySuite não envia a moeda; se vier, é validada.
            $order_currency = isset( $order['currency'] ) ? $order['currency'] : '';
            if ( 'MZN' !== $order_currency || ( isset( $data['currency'] ) && 'MZN' !== strtoupper( (string) $data['currency'] ) ) ) {
                lpps_log( 'Moeda diferente de MZN para ' . $ref );
                lpps_lock_release( $ref );
                wp_send_json( array( 'received' => false, 'error' => 'currency_mismatch' ), 422 );
            }

            // O valor é obrigatório e tem de ser igual ao do pedido (comparação em centavos).
            if ( ! isset( $data['amount'] ) || ! is_numeric( $data['amount'] )
                    || (int) round( (float) $data['amount'] * 100 ) !== (int) round( (float) $order['amount'] * 100 ) ) {
                lpps_log( 'Valor em falta ou diferente do esperado para ' . $ref );
                lpps_lock_release( $ref );
                wp_send_json( array( 'received' => false, 'error' => 'amount_mismatch' ), 422 );
            }

            $existing_user = get_user_by( 'email', $order['email'] );
            $expires       = lpps_compute_expiry( $order, $existing_user ? (int) $existing_user->ID : 0 );

            $meta_args = array(
                    'level_id'         => $order['level_id'],
                    'subscriber_id'    => $pid,
                    'subscriber_email' => $order['email'],
                    'price'            => $order['amount'],
                    'description'      => $order['level_name'],
                    'payment_gateway'  => 'paysuite',
                    'payment_status'   => 'active',
                    'interval'         => $order['length_unit'],
                    'interval_count'   => $order['length'],
                    'site'             => $order['site'],
                    'plan'             => '',
                    'expires'          => $expires,
            );

            if ( $existing_user ) {
                $user_id = leaky_paywall_update_subscriber( null, $order['email'], $pid, $meta_args ); // renovação / upgrade
            } else {
                $user_id = leaky_paywall_new_subscriber( null, $order['email'], $pid, $meta_args );
            }

            if ( ! $user_id ) {
                lpps_log( 'Falha ao activar subscritor para ' . $ref );
                lpps_lock_release( $ref );
                wp_send_json( array( 'received' => false, 'error' => 'activation_failed' ), 500 );
            }

            // Garante a data de expiração, mesmo que o Leaky Paywall não a tenha gravado.
            lpps_force_expiry( (int) $user_id, $expires, $order );

            // Cria a transação (relatórios de receita / subscritores pagos).
            lpps_record_transaction( (int) $user_id, $order, $pid, $ref, $expires );

            $order['status']     = 'paid';
            $order['payment_id'] = $pid;
            $order['paid_at']    = time();
            $order['expires']    = $expires;
            update_option( 'lpps_order_' . $ref, $order, false );

            lpps_lock_release( $ref );

            do_action( 'leaky_paywall_paysuite_signup', $user_id );

            wp_send_json( array( 'received' => true ), 200 );
        }
    }

    return true;
}

lpps_define_gateway_class();

/* -------------------------------------------------------------------------
 * 4. Expiração, transações e bloqueio
 * ---------------------------------------------------------------------- */

/**
 * Data de expiração (Y-m-d H:i:s). Numa renovação com acesso ainda válido,
 * soma ao fim do período actual em vez de a partir de hoje.
 * length_unit = day|week|month|year. length 0 / "unlimited" => 'never' (nunca expira, intencional).
 */
function lpps_compute_expiry( $order, $user_id = 0 ) {
    $length = isset( $order['length'] ) ? (int) $order['length'] : 0;
    $unit   = isset( $order['length_unit'] ) ? strtolower( (string) $order['length_unit'] ) : '';

    if ( $length <= 0 || ! in_array( $unit, array( 'day', 'days', 'week', 'weeks', 'month', 'months', 'year', 'years' ), true ) ) {
        // Nível sem duração definida: respeita o nível, mas deixa aviso no log.
        lpps_log( 'Nível ' . $order['level_id'] . ' sem duração válida (length=' . $length . ', unit=' . $unit . '). Acesso sem expiração.' );
        return '';
    }

    $unit = rtrim( $unit, 's' );
    $base = time();

    if ( $user_id ) {
        $current = lpps_get_current_expiry( $user_id, $order['site'] );
        if ( $current && $current > $base ) {
            $base = $current;
        }
    }

    return gmdate( 'Y-m-d 23:59:59', strtotime( '+' . $length . ' ' . $unit, $base ) );
}

function lpps_expiry_meta_key( $site = '' ) {
    $mode = function_exists( 'leaky_paywall_get_current_mode' ) ? leaky_paywall_get_current_mode() : 'live';
    if ( '' === $site && function_exists( 'leaky_paywall_get_current_site' ) ) {
        $site = leaky_paywall_get_current_site();
    }
    return '_issuem_leaky_paywall_' . $mode . '_expires' . $site;
}

function lpps_get_current_expiry( $user_id, $site = '' ) {
    $val = get_user_meta( $user_id, lpps_expiry_meta_key( $site ), true );
    if ( empty( $val ) || 'never' === $val ) {
        return 0;
    }
    $ts = strtotime( $val . ' UTC' );
    return $ts ? $ts : 0;
}

/** Se o Leaky Paywall não gravou a expiração, grava aqui. */
function lpps_force_expiry( $user_id, $expires, $order ) {
    if ( '' === $expires ) {
        return;
    }
    $key = lpps_expiry_meta_key( $order['site'] );
    if ( get_user_meta( $user_id, $key, true ) !== $expires ) {
        update_user_meta( $user_id, $key, $expires );
    }
}

/**
 * Cria o post lp_transaction (alimenta os relatórios do Leaky Paywall).
 * Os nomes das chaves seguem o que o Leaky Paywall grava nas transações dos outros gateways.
 * Se algum relatório continuar a zero, compara com uma transação do Stripe/manual
 * (campos personalizados do post) e ajusta via o filtro 'lpps_transaction_meta'.
 */
function lpps_record_transaction( $user_id, $order, $pid, $ref, $expires ) {
    // Idempotente: uma transação por referência.
    $found = get_posts(
            array(
                    'post_type'   => 'lp_transaction',
                    'post_status' => 'any',
                    'meta_key'    => '_lpps_reference', // phpcs:ignore WordPress.DB.SlowDBQuery
                    'meta_value'  => $ref,              // phpcs:ignore WordPress.DB.SlowDBQuery
                    'fields'      => 'ids',
                    'numberposts' => 1,
            )
    );
    if ( $found ) {
        return (int) $found[0];
    }

    $user = get_userdata( $user_id );
    $mode = function_exists( 'leaky_paywall_get_current_mode' ) ? leaky_paywall_get_current_mode() : 'live';

    $meta = array(
            '_email'             => $order['email'],
            '_login'             => $user ? $user->user_login : '',
            '_first_name'        => isset( $order['first_name'] ) ? $order['first_name'] : '',
            '_last_name'         => isset( $order['last_name'] ) ? $order['last_name'] : '',
            '_level_id'          => $order['level_id'],
            '_level_name'        => $order['level_name'],
            '_price'             => $order['amount'],
            '_currency'          => isset( $order['currency'] ) ? $order['currency'] : 'MZN',
            '_gateway'           => 'paysuite',
            '_payment_gateway'   => 'paysuite',
            '_gateway_txn_id'    => $pid,
            '_transaction_id'    => $pid,
            '_subscriber_id'     => $pid,
            '_payment_status'    => 'active',
            '_transaction_status' => 'paid',
            '_status'            => 'paid',
            '_is_recurring'      => 0,
            '_mode'              => $mode,
            '_site'              => $order['site'],
            '_interval'          => $order['length_unit'],
            '_interval_count'    => $order['length'],
            '_expires'           => $expires,
            '_lpps_reference'    => $ref,
    );
    $meta = apply_filters( 'lpps_transaction_meta', $meta, $order, $user_id );

    $txn_id = wp_insert_post(
            array(
                    'post_type'   => 'lp_transaction',
                    'post_status' => 'publish',
                    'post_title'  => $order['email'],
                    'post_author' => $user_id,
                    'meta_input'  => $meta,
            ),
            true
    );

    if ( is_wp_error( $txn_id ) || ! $txn_id ) {
        lpps_log( 'Falha ao criar transação para ' . $ref . ': ' . ( is_wp_error( $txn_id ) ? $txn_id->get_error_message() : 'desconhecido' ) );
        return 0;
    }

    do_action( 'leaky_paywall_paysuite_transaction_created', $txn_id, $user_id, $order );
    return (int) $txn_id;
}

/**
 * Bloqueio atómico: add_option falha se a linha já existir (chave única em option_name).
 * Bloqueios com mais de 60 s são considerados abandonados (processo morreu).
 */
function lpps_lock_acquire( $ref ) {
    global $wpdb;
    $name = 'lpps_lock_' . $ref;
    $now  = time();

    if ( add_option( $name, $now, '', 'no' ) ) {
        return true;
    }

    // Lê directamente da BD (sem cache) e recupera bloqueios abandonados.
    $held = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB
    if ( $held && ( $now - $held ) > 60 ) {
        // UPDATE condicional: só um processo ganha a recuperação.
        $won = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %d WHERE option_name = %s AND option_value = %d", $now, $name, $held ) ); // phpcs:ignore WordPress.DB
        return 1 === (int) $won;
    }
    return false;
}

function lpps_lock_release( $ref ) {
    delete_option( 'lpps_lock_' . $ref );
}

/* -------------------------------------------------------------------------
 * 5. API PaySuite + tabela local de contactos
 * ---------------------------------------------------------------------- */
define( 'LPPS_DB_VERSION', '1' );

function lpps_api( $token, $method, $path, $args = array() ) {
    $url = LPPS_API_BASE . $path;
    $req = array(
            'method'  => strtoupper( $method ),
            'timeout' => 30,
            'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type'  => 'application/json',
                    'Accept'        => 'application/json',
            ),
    );
    if ( 'GET' === $req['method'] ) {
        if ( $args ) {
            $url = add_query_arg( $args, $url );
        }
    } elseif ( $args ) {
        $req['body'] = wp_json_encode( $args );
    }

    $res = wp_remote_request( $url, $req );
    if ( is_wp_error( $res ) ) {
        return array( 'code' => 0, 'body' => null, 'raw' => '', 'error' => $res->get_error_message() );
    }
    $raw = wp_remote_retrieve_body( $res );
    return array(
            'code'  => (int) wp_remote_retrieve_response_code( $res ),
            'body'  => json_decode( $raw, true ),
            'raw'   => $raw,
            'error' => '',
    );
}

function lpps_contacts_table() {
    global $wpdb;
    return $wpdb->prefix . 'lpps_contacts';
}

function lpps_install_table() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table   = lpps_contacts_table();
    $charset = $wpdb->get_charset_collate();
    dbDelta(
            "CREATE TABLE {$table} (
  id varchar(40) NOT NULL,
  email varchar(190) NOT NULL,
  name varchar(100) NOT NULL DEFAULT '',
  phone varchar(20) NOT NULL DEFAULT '',
  wp_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  remote_created_at varchar(40) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY email (email)
) {$charset};"
    );
    update_option( 'lpps_db_version', LPPS_DB_VERSION );
}
register_activation_hook( __FILE__, 'lpps_install_table' );
add_action( 'plugins_loaded', function () {
    if ( get_option( 'lpps_db_version' ) !== LPPS_DB_VERSION ) {
        lpps_install_table();
    }
}, 5 );

function lpps_contact_get_local( $email ) {
    global $wpdb;
    $table = lpps_contacts_table();
    return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE email = %s", strtolower( trim( $email ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
}

function lpps_contact_save_local( $contact, $fallback_email ) {
    global $wpdb;
    if ( empty( $contact['id'] ) ) {
        return;
    }
    $email = strtolower( trim( ! empty( $contact['email'] ) ? $contact['email'] : $fallback_email ) );
    $user  = get_user_by( 'email', $email );
    $now   = current_time( 'mysql', true );
    $wpdb->replace(
            lpps_contacts_table(),
            array(
                    'id'                => (string) $contact['id'],
                    'email'             => $email,
                    'name'              => mb_substr( (string) ( isset( $contact['name'] ) ? $contact['name'] : '' ), 0, 100 ),
                    'phone'             => mb_substr( (string) ( isset( $contact['phone'] ) ? $contact['phone'] : '' ), 0, 20 ),
                    'wp_user_id'        => $user ? (int) $user->ID : 0,
                    'remote_created_at' => (string) ( isset( $contact['created_at'] ) ? $contact['created_at'] : '' ),
                    'created_at'        => $now,
                    'updated_at'        => $now,
            ),
            array( '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
    );
}

function lpps_contact_delete_local( $email ) {
    global $wpdb;
    $wpdb->delete( lpps_contacts_table(), array( 'email' => strtolower( trim( $email ) ) ), array( '%s' ) );
}

function lpps_resolve_contact( $token, $email, $name, $skip_local = false ) {
    $email = strtolower( trim( $email ) );
    if ( '' === $email || ! is_email( $email ) ) {
        return new WP_Error( 'lpps_email', 'Email inválido.' );
    }

    if ( ! $skip_local ) {
        $local = lpps_contact_get_local( $email );
        if ( $local && ! empty( $local['id'] ) ) {
            return $local['id'];
        }
    }

    $res = lpps_api( $token, 'GET', '/contacts', array( 'email' => $email, 'limit' => 20 ) );
    if ( 200 !== $res['code'] || ! is_array( $res['body'] ) ) {
        return new WP_Error( 'lpps_lookup', 'Procura de contacto falhou (HTTP ' . $res['code'] . '): ' . ( $res['error'] ? $res['error'] : $res['raw'] ) );
    }
    if ( ! empty( $res['body']['data'] ) && is_array( $res['body']['data'] ) ) {
        foreach ( $res['body']['data'] as $c ) {
            if ( isset( $c['email'], $c['id'] ) && strtolower( (string) $c['email'] ) === $email ) {
                lpps_contact_save_local( $c, $email );
                return $c['id'];
            }
        }
    }

    $res = lpps_api( $token, 'POST', '/contacts', array( 'name' => mb_substr( $name, 0, 100 ), 'email' => $email ) );
    if ( in_array( $res['code'], array( 200, 201 ), true ) && ! empty( $res['body']['data']['id'] ) ) {
        lpps_contact_save_local( $res['body']['data'], $email );
        return $res['body']['data']['id'];
    }
    return new WP_Error( 'lpps_create', 'Criação de contacto falhou (HTTP ' . $res['code'] . '): ' . ( $res['error'] ? $res['error'] : $res['raw'] ) );
}

function lpps_get_level( $level_id ) {
    if ( function_exists( 'get_leaky_paywall_subscription_level' ) ) {
        $level = get_leaky_paywall_subscription_level( $level_id );
        if ( is_array( $level ) ) {
            return $level;
        }
    }
    if ( function_exists( 'get_level_by_level_id' ) ) {
        $level = get_level_by_level_id( $level_id );
        if ( is_array( $level ) ) {
            return $level;
        }
    }
    $settings = function_exists( 'get_leaky_paywall_settings' ) ? get_leaky_paywall_settings() : array();
    return ( isset( $settings['levels'][ $level_id ] ) && is_array( $settings['levels'][ $level_id ] ) ) ? $settings['levels'][ $level_id ] : array();
}

function lpps_log( $message ) {
    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
        error_log( '[PaySuite] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
    }
}