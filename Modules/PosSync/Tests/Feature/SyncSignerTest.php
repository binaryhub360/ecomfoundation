<?php

namespace Modules\PosSync\Tests\Feature;

use Modules\PosSync\Services\PosPinger;
use Modules\PosSync\Services\SyncSigner;
use PHPUnit\Framework\TestCase;

/**
 * The POS module (Modules/EcomSync/Utils/SyncSigner.php) checks the same
 * vectors file, so both sides are guaranteed to sign identically.
 */
class SyncSignerTest extends TestCase
{
    public function test_shared_vectors_reproduce(): void
    {
        $file = json_decode(file_get_contents(__DIR__ . '/../Fixtures/sync_signer_vectors.json'), true);
        $this->assertNotEmpty($file['vectors']);

        foreach ($file['vectors'] as $vector) {
            $canonical = SyncSigner::canonical(
                $vector['method'],
                $vector['endpoint'],
                $vector['query'],
                $vector['timestamp'],
                $vector['nonce'],
                $vector['body']
            );

            $this->assertSame($vector['expected_canonical'], $canonical, $vector['name']);
            $this->assertSame($vector['expected_signature'], SyncSigner::sign($vector['secret'], $canonical), $vector['name']);
            $this->assertTrue(SyncSigner::verify($vector['secret'], $canonical, $vector['expected_signature']), $vector['name']);
            $this->assertFalse(SyncSigner::verify($vector['secret'] . 'x', $canonical, $vector['expected_signature']), $vector['name']);
        }
    }

    public function test_query_order_does_not_change_signature(): void
    {
        $a = SyncSigner::canonical('GET', '/x', ['b' => '2', 'a' => '1'], '1', 'n', '');
        $b = SyncSigner::canonical('GET', '/x', ['a' => '1', 'b' => '2'], '1', 'n', '');

        $this->assertSame($a, $b);
    }

    public function test_nonce_is_uuid_v4(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', SyncSigner::nonce());
        $this->assertNotSame(SyncSigner::nonce(), SyncSigner::nonce());
    }

    public function test_pos_ping_endpoint_is_relative_to_pos_api_root(): void
    {
        $this->assertSame('/ping', PosPinger::endpointFromUrl('https://pos.example.com/api/ecomsync/v1/ping'));
        $this->assertSame('/ping', PosPinger::endpointFromUrl('https://example.com/pos/public/api/ecomsync/v1/ping/?x=1'));
    }
}
