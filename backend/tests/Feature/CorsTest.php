<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * CORS acotado al frontend propio (F11).
 *
 * Comprueba comportamiento real sobre /api/recommendation_types: el origen
 * propio recibe su ACAO y un origen ajeno no recibe ni su origen ni `*`,
 * en petición simple y en preflight OPTIONS. Si cors.php volviera a `['*']`,
 * los casos de origen ajeno fallan porque recibirían `*`.
 */
class CorsTest extends TestCase
{
    private function ownOrigin(): string
    {
        $origin = config('app.frontend_url', 'http://localhost:4200');

        return is_string($origin) && $origin !== '' ? $origin : 'http://localhost:4200';
    }

    public function test_el_origen_propio_recibe_su_acao_en_peticion_simple(): void
    {
        $own = $this->ownOrigin();

        $response = $this->get('/api/recommendation_types', ['Origin' => $own]);

        $this->assertSame($own, $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_el_origen_ajeno_no_recibe_acao_en_peticion_simple(): void
    {
        $foreign = 'https://evil.example';

        $response = $this->get('/api/recommendation_types', ['Origin' => $foreign]);
        $acao = $response->headers->get('Access-Control-Allow-Origin');

        $this->assertTrue(
            $acao !== $foreign && $acao !== '*',
            "Origen ajeno no debe recibir ACAO propio ni '*', recibido: " . var_export($acao, true)
        );
    }

    public function test_el_origen_propio_recibe_su_acao_en_preflight(): void
    {
        $own = $this->ownOrigin();

        $response = $this->call('OPTIONS', '/api/recommendation_types', [], [], [], [
            'HTTP_ORIGIN' => $own,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);

        $this->assertSame($own, $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_el_origen_ajeno_no_recibe_acao_en_preflight(): void
    {
        $foreign = 'https://evil.example';

        $response = $this->call('OPTIONS', '/api/recommendation_types', [], [], [], [
            'HTTP_ORIGIN' => $foreign,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);
        $acao = $response->headers->get('Access-Control-Allow-Origin');

        $this->assertTrue(
            $acao !== $foreign && $acao !== '*',
            "Preflight ajeno no debe recibir ACAO propio ni '*', recibido: " . var_export($acao, true)
        );
    }
}
