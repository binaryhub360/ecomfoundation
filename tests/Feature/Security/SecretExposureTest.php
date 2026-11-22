<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

/**
 * SEC-26: the PhonePe client secret was served to unauthenticated callers.
 */
class SecretExposureTest extends TestCase
{
    public function test_phonepe_endpoint_does_not_return_the_client_secret(): void
    {
        putenv('PHONEPE_CLIENT_SECRET=super-secret-value');
        $_ENV['PHONEPE_CLIENT_SECRET'] = $_SERVER['PHONEPE_CLIENT_SECRET'] = 'super-secret-value';

        $response = $this->getJson('/api/v2/phonepe-credentials', [
            'System-Key' => 'test-system-key',
        ]);

        $response->assertOk()->assertJsonMissingPath('client_secret');
        $this->assertStringNotContainsString('super-secret-value', $response->getContent());
    }
}
