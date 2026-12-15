<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Fixtures\CatalogRecords;
use Tests\TestCase;

class ProductKeyInventoryTest extends TestCase
{
    use CatalogRecords, LazilyRefreshDatabase;

    private const HMAC_SECRET = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        // Use a deterministic test-only secret to verify stored fingerprints //
        config(['inventory.hmac_secret' => 'base64:'.base64_encode(self::HMAC_SECRET)]);
    }

    public function test_manual_entry_encrypts_keys_and_only_returns_inventory_metadata(): void
    {
        // Add a known test key so the stored ciphertext and API output can be compared //
        $owner = User::factory()->create();
        $offer = $this->createOwnedOffer($owner);
        $this->signInAs($owner);

        $created = $this->postJson("/api/offers/{$offer}/keys", ['key' => '  AbC-123  '])
            ->assertCreated()->assertJsonPath('data.status', 'available')
            ->assertJsonMissingPath('data.key')->assertJsonMissingPath('data.encrypted_key')
            ->assertJsonMissingPath('data.key_fingerprint');
        $id = $created->json('data.id');
        // Inspect the stored row separately from the public inventory response //
        $record = DB::table('product_keys')->find($id);

        $this->assertSame($offer, $record->offer_id);
        $this->assertNotSame('AbC-123', $record->encrypted_key);
        $this->assertSame('AbC-123', Crypt::decryptString($record->encrypted_key));
        $platformId = DB::table('product_key_platforms')->where('name', 'PC')->soleValue('id');
        $this->assertSame(hash_hmac('sha256', json_encode([(int) $platformId, 'ABC-123']), self::HMAC_SECRET, true), $record->key_fingerprint);

        $this->getJson("/api/offers/{$offer}/keys?per_page=1")->assertOk()
            ->assertJsonPath('data', [['id' => $id, 'status' => 'available']])
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.stock', ['total' => 1, 'available' => 1]);

        $this->postJson("/api/offers/{$offer}/keys", ['key' => "abc\ndef"])
            ->assertUnprocessable()->assertJsonValidationErrors('key');
        $this->assertDatabaseCount('product_keys', 1);
    }

    public function test_manual_and_csv_entries_share_platform_wide_duplicate_detection(): void
    {
        // Use several offers to test duplicate detection across the same and different platforms //
        $firstOwner = User::factory()->create();
        $firstOffer = $this->createOwnedOffer($firstOwner);
        $secondOwner = User::factory()->create();
        $secondOffer = $this->createOwnedOffer($secondOwner, 'other', 'pc');
        $otherPlatform = $this->createOwnedOffer($secondOwner, 'console', 'Console');

        $this->signInAs($firstOwner);
        $this->postJson("/api/offers/{$firstOffer}/keys", ['key' => "\u{00a0}AbC-123\u{00a0}"])->assertCreated();

        $this->signInAs($secondOwner);
        $this->upload($secondOffer, "\xEF\xBB\xBF\"key\"\r\nabc-123\r\n\"Unique-Key\"\r\nUNIQUE-KEY\r\nA,B\r\nABC123\r\n\"unclosed")
            ->assertOk()->assertExactJson([
                'imported' => 2,
                'rejected' => [
                    ['row' => 2, 'reason' => 'duplicate'],
                    ['row' => 4, 'reason' => 'duplicate'],
                    ['row' => 5, 'reason' => 'invalid'],
                    ['row' => 7, 'reason' => 'invalid'],
                ],
            ]);

        $this->signInAs($firstOwner);
        $this->postJson("/api/offers/{$firstOffer}/keys", ['key' => ' unique-key '])->assertConflict();
        $this->signInAs($secondOwner);
        $this->postJson("/api/offers/{$otherPlatform}/keys", ['key' => 'ABC-123'])->assertCreated();
        $this->assertDatabaseCount('product_keys', 4);
    }

    public function test_manual_entry_reads_the_key_only_from_the_request_body(): void
    {
        // Supply keys through different input locations to check which are accepted //
        $owner = User::factory()->create();
        $offer = $this->createOwnedOffer($owner);
        $this->signInAs($owner);
        $url = "/api/offers/{$offer}/keys";

        $this->postJson($url.'?key=QUERY-ONLY')->assertUnprocessable()->assertJsonValidationErrors('key');
        $this->post($url.'?key=QUERY-ONLY', [], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('key');
        $this->assertDatabaseCount('product_keys', 0);

        $this->postJson($url, ['key' => 'JSON-KEY'])->assertCreated();
        $this->post($url, ['key' => 'FORM-KEY'], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_csv_import_keeps_processing_after_an_unclosed_quote(): void
    {
        // Place a malformed physical row ahead of a valid key //
        $owner = User::factory()->create();
        $offer = $this->createOwnedOffer($owner);
        $this->signInAs($owner);

        $this->upload($offer, "key\r\nBEFORE\r\n\"unclosed\r\nAFTER\r\n\"COMMA,KEY\"\r\n\"QUOTED\"\"KEY\"")
            ->assertOk()->assertExactJson([
                'imported' => 4,
                'rejected' => [['row' => 3, 'reason' => 'invalid']],
            ]);

        $this->postJson("/api/offers/{$offer}/keys", ['key' => 'AFTER'])->assertConflict();
        $this->assertDatabaseCount('product_keys', 4);
    }

    public function test_inventory_and_catalog_use_the_same_platform_identity(): void
    {
        // Use case and accent variants to exercise platform identity in catalog and inventory //
        $firstOwner = User::factory()->create();
        $product = $this->createProduct('first-game', ['platform' => 'PlayStátion']);
        $firstOffer = $this->createOffer($product, $this->createSeller('first-shop', ['owner_user_id' => $firstOwner->id]));
        $secondOwner = User::factory()->create();
        $secondOffer = $this->createOwnedOffer($secondOwner, 'second-game', 'PlayStation');

        $this->getJson('/api/products?platform=playstation')->assertOk()->assertJsonCount(2, 'data');

        $this->signInAs($firstOwner);
        $this->postJson("/api/offers/{$firstOffer}/keys", ['key' => 'SHARED-KEY'])->assertCreated();

        $this->signInAs(User::factory()->create(['is_admin' => true]));
        $this->patchJson("/api/admin/products/{$product}", ['platform' => 'PlayStation'])
            ->assertOk()->assertJsonPath('data.platform', 'PlayStation');

        $this->signInAs($secondOwner);
        $this->upload($secondOffer, "key\nSHARED-KEY\n")->assertOk()->assertExactJson([
            'imported' => 0,
            'rejected' => [['row' => 2, 'reason' => 'duplicate']],
        ]);

        $this->assertDatabaseCount('product_keys', 1);
    }

    public function test_platform_migration_keeps_legacy_inactive_keys_in_the_duplicate_check(): void
    {
        // Seed inactive legacy inventory before recomputing platform fingerprints //
        $owner = User::factory()->create();
        $oldOffer = $this->createOwnedOffer($owner, 'first-game', 'PlayStátion');
        $targetOffer = $this->createOwnedOffer($owner, 'second-game', 'PlayStation');
        $encrypted = Crypt::encryptString('LEGACY-KEY');
        $id = $this->addKey($oldOffer, [
            'status' => 'inactive',
            'encrypted_key' => $encrypted,
            'key_fingerprint' => hash_hmac('sha256', json_encode(['PLAYSTÁTION', 'LEGACY-KEY']), self::HMAC_SECRET, true),
        ]);

        $migration = require database_path('migrations/2026_12_14_150000_resolve_product_key_platforms.php');
        $migration->up();

        $this->signInAs($owner);
        $this->postJson("/api/offers/{$targetOffer}/keys", ['key' => 'LEGACY-KEY'])->assertConflict();
        $this->assertDatabaseHas('product_keys', ['id' => $id, 'status' => 'inactive', 'encrypted_key' => $encrypted]);
        $this->assertDatabaseCount('product_keys', 1);
    }

    public function test_platform_migration_rolls_back_if_legacy_keys_now_match(): void
    {
        // Create legacy duplicates that collide only after resolving platform identity //
        $owner = User::factory()->create();
        $oldFingerprints = [];

        foreach (['PlayStátion', 'PlayStation'] as $index => $platform) {
            $offer = $this->createOwnedOffer($owner, "game-{$index}", $platform);
            $oldFingerprint = hash_hmac('sha256', json_encode([mb_strtoupper($platform, 'UTF-8'), 'LEGACY-KEY']), self::HMAC_SECRET, true);
            $id = $this->addKey($offer, [
                'encrypted_key' => Crypt::encryptString('LEGACY-KEY'),
                'key_fingerprint' => $oldFingerprint,
            ]);
            $oldFingerprints[$id] = $oldFingerprint;
        }

        $migration = require database_path('migrations/2026_12_14_150000_resolve_product_key_platforms.php');
        $this->assertThrows($migration->up(...), RuntimeException::class, 'Existing inventory contains duplicate keys');

        foreach ($oldFingerprints as $id => $fingerprint) {
            $this->assertSame($fingerprint, DB::table('product_keys')->find($id)->key_fingerprint);
        }

        $this->assertDatabaseCount('product_key_platforms', 0);
    }

    public function test_inventory_is_isolated_across_sellers_and_offers(): void
    {
        // Sign in with separate seller owners and attempt to cross the offer scope //
        $owner = User::factory()->create();
        $offer = $this->createOwnedOffer($owner);
        $key = $this->addKey($offer);
        $otherOwner = User::factory()->create();
        $otherOffer = $this->createOwnedOffer($otherOwner, 'other');
        $otherKey = $this->addKey($otherOffer);
        $secondOwnOffer = $this->createOwnedOffer($owner, 'second');

        $this->getJson("/api/offers/{$offer}/keys")->assertUnauthorized();

        foreach ([$otherOwner, User::factory()->create(['is_admin' => true])] as $outsider) {
            $this->signInAs($outsider);
            $this->getJson("/api/offers/{$offer}/keys")->assertNotFound();
            $this->postJson("/api/offers/{$offer}/keys", ['key' => 'NEW-KEY'])->assertNotFound();
            $this->upload($offer, "key\nCSV-KEY\n")->assertNotFound();
            $this->deleteJson("/api/offers/{$offer}/keys/{$key}")->assertNotFound();
        }

        $this->signInAs($owner);
        $this->getJson("/api/offers/{$offer}/keys")
            ->assertOk()->assertJsonPath('data', [['id' => $key, 'status' => 'available']]);
        $this->deleteJson("/api/offers/{$offer}/keys/{$otherKey}")->assertNotFound();
        $this->deleteJson("/api/offers/{$secondOwnOffer}/keys/{$key}")->assertNotFound();

        $unverified = User::factory()->unverified()->create();
        $unverifiedOffer = $this->createOwnedOffer($unverified, 'unverified');
        $this->signInAs($unverified);
        $this->getJson("/api/offers/{$unverifiedOffer}/keys")->assertForbidden();
        $this->postJson("/api/offers/{$unverifiedOffer}/keys", ['key' => 'NEW-KEY'])->assertForbidden();
        $this->upload($unverifiedOffer, "key\nCSV-KEY\n")->assertForbidden();
        $this->deleteJson("/api/offers/{$unverifiedOffer}/keys/{$key}")->assertForbidden();

        $this->assertDatabaseHas('product_keys', ['id' => $key, 'status' => 'available']);
        $this->assertDatabaseHas('product_keys', ['id' => $otherKey, 'status' => 'available']);
        $this->assertDatabaseCount('product_keys', 2);
    }

    public function test_deactivation_reduces_stock_and_hides_offers_without_releasing_fingerprints(): void
    {
        // Deactivate the final available key and attempt to add the same key again //
        $owner = User::factory()->create();
        $offer = $this->createOwnedOffer($owner);
        $this->signInAs($owner);
        $key = $this->postJson("/api/offers/{$offer}/keys", ['key' => 'LAST-KEY'])
            ->assertCreated()->json('data.id');
        $this->getJson('/api/products/game/offers')->assertOk()->assertJsonPath('data.0.id', $offer);

        $this->deleteJson("/api/offers/{$offer}/keys/{$key}")->assertNoContent();
        $this->deleteJson("/api/offers/{$offer}/keys/{$key}")->assertNoContent();

        $this->getJson('/api/products/game/offers')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/offers/{$offer}/keys")->assertOk()
            ->assertJsonPath('data.0.status', 'inactive')
            ->assertJsonPath('meta.stock', ['total' => 1, 'available' => 0]);
        $this->postJson("/api/offers/{$offer}/keys", ['key' => 'LAST-KEY'])->assertConflict();
        $this->assertDatabaseCount('product_keys', 1);
    }

    public function test_deactivation_preserves_reserved_sold_and_assigned_keys(): void
    {
        // Set up keys in several states before attempting to deactivate each one //
        $owner = User::factory()->create();
        $seller = $this->createSeller('shop', ['owner_user_id' => $owner->id]);
        $offer = $this->createOffer($this->createProduct('game'), $seller);
        $history = $this->createOrderHistory($offer, $seller, User::factory()->create());
        $keys = [
            $this->addKey($offer, ['status' => 'reserved']),
            $this->addKey($offer, ['status' => 'sold']),
            $this->addKey($offer, ['order_item_id' => $history['item']]),
        ];
        $this->signInAs($owner);

        foreach ($keys as $key) {
            $this->deleteJson("/api/offers/{$offer}/keys/{$key}")->assertConflict();
        }

        $this->assertDatabaseHas('product_keys', ['id' => $keys[0], 'status' => 'reserved']);
        $this->assertDatabaseHas('product_keys', ['id' => $keys[1], 'status' => 'sold']);
        $this->assertDatabaseHas('product_keys', ['id' => $keys[2], 'order_item_id' => $history['item'], 'status' => 'available']);
        $this->getJson("/api/offers/{$offer}/keys")->assertOk()
            ->assertJsonPath('meta.stock', ['total' => 3, 'available' => 0]);
    }

    public function test_invalid_csv_envelopes_leave_inventory_unchanged(): void
    {
        // Send invalid file-level inputs and verify that no inventory rows are created //
        $owner = User::factory()->create();
        $offer = $this->createOwnedOffer($owner);
        $this->signInAs($owner);

        $this->upload($offer, "keys\nVALID-KEY\n")->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload($offer, "key,extra\nVALID-KEY,extra\n")->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload($offer, "key\n".str_repeat("VALID-KEY\n", 1001))
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload($offer, "key\n".str_repeat('A', 1024 * 1024))
            ->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->assertDatabaseCount('product_keys', 0);
    }

    public function test_archived_offers_keep_inventory_readable_and_reject_new_stock(): void
    {
        // Keep an inventory record on an archived offer to exercise both reads and writes //
        $owner = User::factory()->create();
        $offer = $this->createOwnedOffer($owner);
        $existing = $this->addKey($offer);
        $this->signInAs($owner);
        $this->deleteJson("/api/offers/{$offer}")->assertNoContent();

        $this->getJson("/api/offers/{$offer}/keys")->assertOk()->assertJsonPath('data.0.id', $existing);
        $this->postJson("/api/offers/{$offer}/keys", ['key' => 'NEW-KEY'])->assertConflict();
        $this->upload($offer, "key\nCSV-KEY\n")->assertConflict();
        $this->assertDatabaseCount('product_keys', 1);
    }

    public function test_a_product_platform_can_change_until_a_key_exists(): void
    {
        // Change the platform before and after the first key establishes a fingerprint scope //
        $admin = User::factory()->create(['is_admin' => true]);
        $owner = User::factory()->create();
        $product = $this->createProduct('game');
        $seller = $this->createSeller('shop', ['owner_user_id' => $owner->id]);
        $offer = $this->createOffer($product, $seller);

        $this->signInAs($admin);
        $this->patchJson("/api/admin/products/{$product}", ['platform' => 'Console'])->assertOk();

        $this->signInAs($owner);
        $key = $this->postJson("/api/offers/{$offer}/keys", ['key' => 'PLATFORM-KEY'])->assertCreated()->json('data.id');
        $this->deleteJson("/api/offers/{$offer}/keys/{$key}")->assertNoContent();

        $this->signInAs($admin);
        $this->patchJson("/api/admin/products/{$product}", ['platform' => 'PC'])->assertConflict();
        $this->patchJson("/api/admin/products/{$product}", ['platform' => 'console'])->assertOk();
        $this->assertDatabaseHas('products', ['id' => $product, 'platform' => 'console']);
    }

    public function test_writes_are_unavailable_without_a_valid_independent_hmac_secret(): void
    {
        // Try inventory writes with missing and invalid fingerprint configuration //
        $owner = User::factory()->create();
        $offer = $this->createOwnedOffer($owner);
        $this->signInAs($owner);

        foreach (['', 'not-base64', 'base64:'.base64_encode(Crypt::getKey())] as $secret) {
            config(['inventory.hmac_secret' => $secret]);
            $this->postJson("/api/offers/{$offer}/keys", ['key' => 'NEW-KEY'])->assertServiceUnavailable();
        }

        $this->assertDatabaseCount('product_keys', 0);
    }

    private function createOwnedOffer(User $owner, string $slug = 'game', string $platform = 'PC'): int
    {
        return $this->createOffer(
            $this->createProduct($slug, ['platform' => $platform]),
            $this->createSeller("{$slug}-shop", ['owner_user_id' => $owner->id]),
        );
    }

    private function signInAs(User $user): void
    {
        Auth::forgetGuards();
        $this->actingAs($user, 'web');
    }

    private function upload(int $offer, string $contents): TestResponse
    {
        return $this->post("/api/offers/{$offer}/keys/import", [
            'file' => UploadedFile::fake()->createWithContent('keys.csv', $contents),
        ], ['Accept' => 'application/json']);
    }
}
