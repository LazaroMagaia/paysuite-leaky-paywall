<?php

use PHPUnit\Framework\TestCase;

class WebhookTest extends TestCase
{

    const SECRET = 'segredo';
    const REF = 'LP1xabc123def456';

    protected function setUp(): void
    {
        lpps_test_reset();
    }

    private function order(array $over = array()): void
    {
        $GLOBALS['lpps_options']['lpps_order_' . self::REF] = array_merge(
            array(
                'status' => 'pending',
                'contact_id' => 'c1',
                'email' => 'ana@example.com',
                'first_name' => 'Ana',
                'last_name' => 'Silva',
                'level_id' => 1,
                'level_name' => 'Mensal',
                'amount' => 100.0,
                'currency' => 'MZN',
                'length' => 1,
                'length_unit' => 'month',
                'site' => '',
                'created' => time(),
            ),
            $over
        );
    }

    private function stored(): array
    {
        return $GLOBALS['lpps_options']['lpps_order_' . self::REF];
    }

    private function event(string $type = 'payment.success', array $data = array()): array
    {
        return array(
            'event' => $type,
            'data' => array_merge(array('id' => 'pay_1', 'reference' => self::REF, 'amount' => 100), $data),
        );
    }

    /** Executa o webhook com o corpo e a assinatura dados. Devolve null se o plugin não responder. */
    private function call_raw(string $raw, ?string $sig): ?array
    {
        $_GET['listener'] = 'paysuite';
        if (null === $sig) {
            unset($_SERVER['HTTP_X_SIGNATURE']);
        } else {
            $_SERVER['HTTP_X_SIGNATURE'] = $sig;
        }

        LPPS_Php_Input_Stream::$body = $raw;
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', 'LPPS_Php_Input_Stream');

        try {
            (new Leaky_Paywall_Payment_Gateway_Paysuite())->process_webhooks();
            return null;
        } catch (LPPS_Json $e) {
            return array('data' => $e->data, 'status' => $e->status);
        } finally {
            stream_wrapper_restore('php');
        }
    }

    private function send(array $evt, string $secret = self::SECRET): ?array
    {
        $raw = json_encode($evt);
        return $this->call_raw($raw, hash_hmac('sha256', $raw, $secret));
    }

    public function test_ignora_pedidos_sem_listener(): void
    {
        $_GET = array();
        $this->assertNull((new Leaky_Paywall_Payment_Gateway_Paysuite())->process_webhooks());
    }

    public function test_sem_assinatura_devolve_401(): void
    {
        $r = $this->call_raw(json_encode($this->event()), null);
        $this->assertSame(401, $r['status']);
        $this->assertSame('missing_signature', $r['data']['error']);
    }

    public function test_sem_segredo_configurado_devolve_401(): void
    {
        $GLOBALS['lpps_settings']['paysuite_webhook_secret'] = '';
        $this->order();
        $r = $this->send($this->event());
        $this->assertSame(401, $r['status']);
        $this->assertSame(array(), $GLOBALS['lpps_calls']);
    }

    public function test_assinatura_invalida_devolve_401_e_nao_ativa(): void
    {
        $this->order();
        $r = $this->send($this->event(), 'segredo-errado');
        $this->assertSame(401, $r['status']);
        $this->assertSame('invalid_signature', $r['data']['error']);
        $this->assertSame('pending', $this->stored()['status']);
        $this->assertSame(array(), $GLOBALS['lpps_calls']);
    }

    public function test_payload_invalido_devolve_400(): void
    {
        $raw = 'nao-e-json';
        $r = $this->call_raw($raw, hash_hmac('sha256', $raw, self::SECRET));
        $this->assertSame(400, $r['status']);
    }

    public function test_referencia_que_nao_e_do_plugin_e_ignorada(): void
    {
        $this->order();
        $r = $this->send($this->event('payment.success', array('reference' => 'OUTRA123')));
        $this->assertSame(200, $r['status']);
        $this->assertSame(array(), $GLOBALS['lpps_calls']);
    }

    public function test_pedido_inexistente_responde_200_e_liberta_bloqueio(): void
    {
        $r = $this->send($this->event());
        $this->assertSame(200, $r['status']);
        $this->assertSame(array(), $GLOBALS['lpps_calls']);
        $this->assertArrayNotHasKey('lpps_lock_' . self::REF, $GLOBALS['lpps_options']);
    }

    public function test_pagamento_confirmado_ativa_subscritor_e_regista_transacao(): void
    {
        $this->order();
        $r = $this->send($this->event());

        $this->assertSame(200, $r['status']);
        $this->assertTrue($r['data']['received']);

        $this->assertCount(1, $GLOBALS['lpps_calls']);
        $this->assertSame('new', $GLOBALS['lpps_calls'][0][0]);
        $this->assertSame('pay_1', $GLOBALS['lpps_calls'][0][2]);

        $order = $this->stored();
        $this->assertSame('paid', $order['status']);
        $this->assertSame('pay_1', $order['payment_id']);

        $this->assertCount(1, $GLOBALS['lpps_posts']);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} 23:59:59$/',
            $GLOBALS['lpps_user_meta'][101]['_issuem_leaky_paywall_live_expires']
        );
        $this->assertArrayNotHasKey('lpps_lock_' . self::REF, $GLOBALS['lpps_options']);

        $tags = array_column($GLOBALS['lpps_actions'], 0);
        $this->assertContains('leaky_paywall_paysuite_signup', $tags);
    }

    public function test_webhook_repetido_e_idempotente(): void
    {
        $this->order();
        $this->send($this->event());
        $r = $this->send($this->event());

        $this->assertSame(200, $r['status']);
        $this->assertTrue($r['data']['duplicate']);
        $this->assertCount(1, $GLOBALS['lpps_calls']);
        $this->assertCount(1, $GLOBALS['lpps_posts']);
    }

    public function test_utilizador_existente_e_atualizado_em_vez_de_criado(): void
    {
        $GLOBALS['lpps_users'][7] = (object)array('ID' => 7, 'user_login' => 'ana', 'user_email' => 'ana@example.com');
        $this->order();
        $this->send($this->event());

        $this->assertSame('update', $GLOBALS['lpps_calls'][0][0]);
    }

    public function test_valor_inferior_ao_do_nivel_devolve_422(): void
    {
        $this->order();
        $r = $this->send($this->event('payment.success', array('amount' => 50)));

        $this->assertSame(422, $r['status']);
        $this->assertSame('amount_mismatch', $r['data']['error']);
        $this->assertSame('pending', $this->stored()['status']);
        $this->assertSame(array(), $GLOBALS['lpps_calls']);
        $this->assertArrayNotHasKey('lpps_lock_' . self::REF, $GLOBALS['lpps_options']);
    }

    public function test_bloqueio_em_curso_devolve_409(): void
    {
        $this->order();
        $GLOBALS['lpps_options']['lpps_lock_' . self::REF] = time();

        $r = $this->send($this->event());

        $this->assertSame(409, $r['status']);
        $this->assertSame(array(), $GLOBALS['lpps_calls']);
    }

    public function test_bloqueio_abandonado_e_recuperado(): void
    {
        $this->order();
        $GLOBALS['lpps_options']['lpps_lock_' . self::REF] = time() - 120;

        $r = $this->send($this->event());

        $this->assertSame(200, $r['status']);
        $this->assertSame('paid', $this->stored()['status']);
    }

    public function test_falha_na_ativacao_devolve_500_e_nao_marca_pago(): void
    {
        $this->order();
        $GLOBALS['lpps_fail_activation'] = true;

        $r = $this->send($this->event());

        $this->assertSame(500, $r['status']);
        $this->assertSame('activation_failed', $r['data']['error']);
        $this->assertSame('pending', $this->stored()['status']);
        $this->assertArrayNotHasKey('lpps_lock_' . self::REF, $GLOBALS['lpps_options']);
    }

    public function falhas(): array
    {
        return array(
            'falhado' => array('payment.failed'),
            'cancelado' => array('payment.cancelled'),
            'expirado' => array('payment.expired'),
        );
    }

    /** @dataProvider falhas */
    public function test_pagamento_nao_concluido_marca_falhado_sem_tocar_no_subscritor(string $type): void
    {
        $this->order();
        $r = $this->send($this->event($type));

        $this->assertSame(200, $r['status']);
        $this->assertSame('failed', $this->stored()['status']);
        $this->assertSame(array(), $GLOBALS['lpps_calls']);
        $this->assertSame(array(), $GLOBALS['lpps_posts']);
    }

    public function test_falha_nunca_despromove_pedido_ja_pago(): void
    {
        $this->order(array('status' => 'paid'));
        $this->send($this->event('payment.failed'));

        $this->assertSame('paid', $this->stored()['status']);
    }

    public function invalidos(): array
    {
        return array(
            'valor superior' => array(array(), array('amount' => 150), 'amount_mismatch'),
            'sem valor' => array(array(), array('amount' => null), 'amount_mismatch'),
            'pedido em USD' => array(array('currency' => 'USD'), array(), 'currency_mismatch'),
            'webhook em USD' => array(array(), array('currency' => 'USD'), 'currency_mismatch'),
        );
    }

    /** @dataProvider invalidos */
    public function test_valor_ou_moeda_invalidos_nao_ativam(array $order, array $data, string $error): void
    {
        $this->order($order);
        $r = $this->send($this->event('payment.success', $data));

        $this->assertSame(422, $r['status']);
        $this->assertSame($error, $r['data']['error']);
        $this->assertSame('pending', $this->stored()['status']);
        $this->assertSame(array(), $GLOBALS['lpps_calls']);
    }
}