<?php

namespace Tests\Unit;

use App\Services\WhatsAppCloudApiService;
use Tests\TestCase;

class WhatsAppCloudApiServiceTest extends TestCase
{
    private WhatsAppCloudApiService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new WhatsAppCloudApiService();
    }

    public function test_normalize_phone_08_prefix(): void
    {
        $this->assertSame('6281234567890', $this->service->normalizePhone('081234567890'));
    }

    public function test_normalize_phone_62_prefix(): void
    {
        $this->assertSame('6281234567890', $this->service->normalizePhone('6281234567890'));
    }

    public function test_normalize_phone_plus62_prefix(): void
    {
        $this->assertSame('6281234567890', $this->service->normalizePhone('+6281234567890'));
    }

    public function test_normalize_phone_with_spaces_and_dashes(): void
    {
        $this->assertSame('6281234567890', $this->service->normalizePhone('0812-3456 7890'));
    }

    public function test_empty_phone_returns_empty(): void
    {
        $this->assertSame('', $this->service->normalizePhone(''));
    }

    public function test_invalid_phone_returns_empty(): void
    {
        $this->assertSame('', $this->service->normalizePhone('12345'));
    }
}
