<?php

use PHPUnit\Framework\TestCase;

class HelpersTest extends TestCase
{

    protected function setUp(): void
    {
        lpps_test_reset();
    }

    private function order(array $over = array()): array
    {
        return array_merge(
            array(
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
            ),
            $over
        );
    }

    private function http(int $code, array $json): void
    {
        $GLOBALS['lpps_http'] = function () use ($code, $json) {
            return array('code' => $code, 'body' => json_encode($json));
        };
    }

    // ---------- Expiração ----------

    public function test_expiracao_um_mes_a_partir_de_hoje(): void
    {
        $this->assertSame(
            gmdate('Y-m-d 23:59:59', strtotime('+1 month')),
            lpps_compute_expiry($this->order())
        );
    }

    public function test_unidade_no_plural_e_aceite(): void
    {
        $this->assertSame(
            gmdate('Y-m-d 23:59:59', strtotime('+2 week')),
            lpps_compute_expiry($this->order(array('length' => 2, 'length_unit' => 'weeks')))
        );
    }

    public function test_nivel_sem_duracao_valida_fica_sem_expiracao(): void
    {
        $this->assertSame('', lpps_compute_expiry($this->order(array('length' => 0))));
        $this->assertSame('', lpps_compute_expiry($this->order(array('length_unit' => 'decada'))));
    }

    public function test_renovacao_com_acesso_valido_soma_ao_fim_do_periodo_atual(): void
    {
        $current = gmdate('Y-m-d 23:59:59', strtotime('+10 days'));
        $GLOBALS['lpps_user_meta'][5]['_issuem_leaky_paywall_live_expires'] = $current;

        $expected = gmdate('Y-m-d 23:59:59', strtotime('+1 month', strtotime($current . ' UTC')));

        $this->assertSame($expected, lpps_compute_expiry($this->order(), 5));
    }

    public function test_renovacao_com_acesso_expirado_conta_a_partir_de_hoje(): void
    {
        $GLOBALS['lpps_user_meta'][5]['_issuem_leaky_paywall_live_expires'] = gmdate('Y-m-d 23:59:59', strtotime('-30 days'));

        $this->assertSame(
            gmdate('Y-m-d 23:59:59', strtotime('+1 month')),
            lpps_compute_expiry($this->order(), 5)
        );
    }

    // ---------- Bloqueio atómico ----------

    public function test_segundo_bloqueio_na_mesma_referencia_falha(): void
    {
        $this->assertTrue(lpps_lock_acquire('LP1xr'));
        $this->assertFalse(lpps_lock_acquire('LP1xr'));
    }

    public function test_bloqueio_abandonado_ha_mais_de_60s_e_recuperado(): void
    {
        $GLOBALS['lpps_options']['lpps_lock_LP1xr'] = time() - 120;
        $this->assertTrue(lpps_lock_acquire('LP1xr'));
    }

    public function test_libertar_bloqueio_permite_novo_bloqueio(): void
    {
        lpps_lock_acquire('LP1xr');
        lpps_lock_release('LP1xr');
        $this->assertTrue(lpps_lock_acquire('LP1xr'));
    }

    // ---------- Transação (segue o README) ----------

    public function test_transacao_segue_o_readme(): void
    {
        $id = lpps_record_transaction(7, $this->order(), 'pay_1', 'LP1xr', '2027-01-31 23:59:59');
        $meta = $GLOBALS['lpps_posts'][$id]['meta'];

        $this->assertGreaterThan(0, (float)$meta['_price']);
        $this->assertSame('paid', $meta['_status']);
        $this->assertTrue(in_array($meta['_is_recurring'], array('', 0, '0'), true));
        $this->assertSame('lp_transaction', $GLOBALS['lpps_posts'][$id]['post']['post_type']);
        $this->assertSame('paysuite', $meta['_payment_gateway']);
    }

    public function test_so_uma_transacao_por_referencia(): void
    {
        $a = lpps_record_transaction(7, $this->order(), 'pay_1', 'LP1xr', '');
        $b = lpps_record_transaction(7, $this->order(), 'pay_1', 'LP1xr', '');

        $this->assertSame($a, $b);
        $this->assertCount(1, $GLOBALS['lpps_posts']);
    }

    // ---------- Cliente da API ----------

    public function test_api_envia_bearer_e_corpo_json_no_post(): void
    {
        $this->http(200, array('data' => array()));

        lpps_api('tok', 'POST', '/payments', array('amount' => 100));

        $call = $GLOBALS['lpps_http_calls'][0];
        $this->assertSame('https://paysuite.tech/api/v1/payments', $call['url']);
        $this->assertSame('POST', $call['args']['method']);
        $this->assertSame('Bearer tok', $call['args']['headers']['Authorization']);
        $this->assertSame(array('amount' => 100), json_decode($call['args']['body'], true));
    }

    public function test_api_get_poe_os_argumentos_no_url(): void
    {
        $this->http(200, array('data' => array()));

        lpps_api('tok', 'GET', '/contacts', array('email' => 'a@b.com'));

        $call = $GLOBALS['lpps_http_calls'][0];
        $this->assertStringContainsString('/contacts?', $call['url']);
        $this->assertStringContainsString('email=a%40b.com', $call['url']);
        $this->assertArrayNotHasKey('body', $call['args']);
    }

    public function test_api_devolve_codigo_e_corpo(): void
    {
        $this->http(422, array('status' => 'error', 'message' => 'x'));

        $r = lpps_api('tok', 'GET', '/x');

        $this->assertSame(422, $r['code']);
        $this->assertSame('error', $r['body']['status']);
    }

    public function test_api_erro_de_rede_devolve_codigo_zero(): void
    {
        $GLOBALS['lpps_http'] = function () {
            return new WP_Error('http_request_failed', 'timeout');
        };

        $r = lpps_api('tok', 'GET', '/x');

        $this->assertSame(0, $r['code']);
        $this->assertSame('timeout', $r['error']);
    }

    // ---------- Contactos ----------

    public function test_contacto_com_email_invalido_devolve_erro(): void
    {
        $r = lpps_resolve_contact('tok', 'nao-e-email', 'Ana');
        $this->assertInstanceOf(WP_Error::class, $r);
        $this->assertSame('lpps_email', $r->get_error_code());
    }

    public function test_contacto_em_cache_local_nao_chama_a_api(): void
    {
        $GLOBALS['lpps_contacts']['ana@example.com'] = array('id' => 'c-local', 'email' => 'ana@example.com');

        $this->assertSame('c-local', lpps_resolve_contact('tok', 'Ana@Example.com', 'Ana'));
        $this->assertCount(0, $GLOBALS['lpps_http_calls']);
    }

    public function test_contacto_existente_no_paysuite_e_reutilizado_e_guardado(): void
    {
        $this->http(200, array('data' => array(
            array('id' => 'c1', 'email' => 'outro@x.com'),
            array('id' => 'c2', 'email' => 'Ana@Example.com', 'name' => 'Ana'),
        )));

        $this->assertSame('c2', lpps_resolve_contact('tok', 'ana@example.com', 'Ana'));
        $this->assertArrayHasKey('ana@example.com', $GLOBALS['lpps_contacts']);
    }

    public function test_contacto_inexistente_e_criado(): void
    {
        $n = 0;
        $GLOBALS['lpps_http'] = function () use (&$n) {
            $n++;
            $body = 1 === $n ? array('data' => array()) : array('data' => array('id' => 'novo', 'name' => 'Ana'));
            return array('code' => 1 === $n ? 200 : 201, 'body' => json_encode($body));
        };

        $this->assertSame('novo', lpps_resolve_contact('tok', 'ana@example.com', 'Ana'));

        $post = json_decode($GLOBALS['lpps_http_calls'][1]['args']['body'], true);
        $this->assertSame('Ana', $post['name']);
        $this->assertSame('ana@example.com', $post['email']);
    }

    public function test_procura_de_contacto_que_falha_devolve_erro(): void
    {
        $this->http(500, array('message' => 'erro'));

        $r = lpps_resolve_contact('tok', 'ana@example.com', 'Ana');

        $this->assertInstanceOf(WP_Error::class, $r);
        $this->assertSame('lpps_lookup', $r->get_error_code());
    }

    public function test_criacao_de_contacto_que_falha_devolve_erro(): void
    {
        $n = 0;
        $GLOBALS['lpps_http'] = function () use (&$n) {
            $n++;
            return 1 === $n
                ? array('code' => 200, 'body' => json_encode(array('data' => array())))
                : array('code' => 422, 'body' => json_encode(array('message' => 'invalido')));
        };

        $r = lpps_resolve_contact('tok', 'ana@example.com', 'Ana');

        $this->assertInstanceOf(WP_Error::class, $r);
        $this->assertSame('lpps_create', $r->get_error_code());
    }
}