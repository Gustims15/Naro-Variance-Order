<?php

namespace Tests\Unit;

use App\Support\CarModels\CarLaneIdentity;
use App\Support\Imports\OrderImport;
use Illuminate\Support\Facades\Validator;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

final class CarLaneIdentityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Validator::swap(new Factory(new Translator(new ArrayLoader, 'en')));
    }

    protected function tearDown(): void
    {
        Validator::clearResolvedInstances();
        parent::tearDown();
    }

    public function test_lane_comes_from_products_not_worksheet_title(): void
    {
        self::assertSame('ELF', CarLaneIdentity::fromProducts([
            ['car' => ' ELF '], ['car' => 'elf'], ['car' => 'ELF'],
        ]));
        // The original row metadata is not rewritten.
        $products = [['car' => ' Elf ']];
        CarLaneIdentity::fromProducts($products);
        self::assertSame(' Elf ', $products[0]['car']);
    }

    public static function invalidProducts(): iterable
    {
        yield 'empty worksheet' => [[]];
        yield 'missing metadata' => [[[]]];
        yield 'null name' => [[['car' => null]]];
        yield 'blank name' => [[['car' => '   ']]];
        yield 'mixed lanes' => [[['car' => 'ELF'], ['car' => 'GIGA']]];
        yield 'partial missing' => [[['car' => 'ELF'], ['car' => null]]];
        yield 'overlength' => [[['car' => str_repeat('A', 101)]]];
    }

    #[DataProvider('invalidProducts')]
    public function test_missing_or_inconsistent_identity_is_rejected(array $products): void
    {
        $this->expectException(RuntimeException::class);
        CarLaneIdentity::fromProducts($products);
    }

    public function test_changed_worksheet_titles_keep_same_model_identity(): void
    {
        foreach (['I53', '2026 Nov Revision'] as $title) {
            CarLaneIdentity::validateStagedSheets([
                ['name' => $title, 'model' => 'ELF', 'products' => [['car' => 'ELF']]],
            ]);
        }
        self::assertSame('ELF', CarLaneIdentity::fromProducts([['car' => 'ELF']]));
    }

    public function test_old_preview_is_rejected_before_publish(): void
    {
        $this->expectException(RuntimeException::class);
        CarLaneIdentity::validateStagedSheets([
            ['name' => 'I53', 'model' => 'I53', 'products' => [['car' => 'ELF']]],
        ]);
    }

    public function test_same_lane_cannot_appear_on_two_worksheets(): void
    {
        $this->expectException(RuntimeException::class);
        CarLaneIdentity::validateStagedSheets([
            ['name' => 'I53', 'model' => 'ELF', 'products' => [['car' => 'ELF']]],
            ['name' => 'I55', 'model' => 'ELF', 'products' => [['car' => 'elf']]],
        ]);
    }

    public function test_historical_duplicate_hash_is_preserved(): void
    {
        $class = new ReflectionClass(OrderImport::class);
        $import = $class->newInstanceWithoutConstructor();
        $method = $class->getMethod('normalizedHash');
        $product = ['car' => 'ELF', 'product' => 'A001', 'duplicate' => null, 'details' => [4 => ['1.000', '1.000']]];
        $period = ['date' => '2026-10-26'];
        $sheet = ['name' => 'I53', 'model' => 'ELF', 'periods' => [$period], 'products' => [$product]];
        $legacyProduct = array_replace($product, ['duplicate' => false, 'details' => array_values($product['details'])]);
        $expected = hash('sha256', json_encode([['I53', [$period], [$legacyProduct]]], JSON_THROW_ON_ERROR));

        self::assertSame($expected, $method->invoke($import, [$sheet]));
        $sheet['model'] = 'I53'; // Same historical payload identity.
        self::assertSame($expected, $method->invoke($import, [$sheet]));
        $sheet['name'] = 'Renamed'; // Provenance change is still a source revision.
        self::assertNotSame($expected, $method->invoke($import, [$sheet]));
    }
}
