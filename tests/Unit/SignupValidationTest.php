<?php

use PHPUnit\Framework\TestCase;

class SignupValidationTest extends TestCase
{

    protected function setUp(): void
    {
        lpps_test_reset();
    }

    private function gateway(array $props = array()): Leaky_Paywall_Payment_Gateway_Paysuite
    {
        $gw = new Leaky_Paywall_Payment_Gateway_Paysuite();
        foreach ($props as $k => $v) {
            $gw->$k = $v;
        }
        return $gw;
    }

    private function status_of(Leaky_Paywall_Payment_Gateway_Paysuite $gw): int
    {
        try {
            $gw->process_signup();
        } catch (LPPS_Die $e) {
            return $e->status;
        }
        $this->fail('wp_die() não foi chamado.');
    }

    public function test_gateway_declara_pagamento_unico(): void
    {
        $this->assertContains('one-time', $this->gateway()->supports);
    }

    public function test_sem_token_devolve_500(): void
    {
        $GLOBALS['lpps_settings']['paysuite_token'] = '';
        $gw = $this->gateway(array('currency' => 'MZN', 'amount' => 100));
        $this->assertSame(500, $this->status_of($gw));
    }

    public function test_moeda_diferente_de_mzn_devolve_400(): void
    {
        $gw = $this->gateway(array('currency' => 'USD', 'amount' => 100));
        $this->assertSame(400, $this->status_of($gw));
    }

    public function test_valor_abaixo_do_minimo_devolve_400(): void
    {
        $gw = $this->gateway(array('currency' => 'MZN', 'amount' => 5));
        $this->assertSame(400, $this->status_of($gw));
    }

    public function test_valor_acima_do_maximo_devolve_400(): void
    {
        $gw = $this->gateway(array('currency' => 'MZN', 'amount' => 2000000));
        $this->assertSame(400, $this->status_of($gw));
    }
}