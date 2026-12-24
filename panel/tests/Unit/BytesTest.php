<?php

namespace Tests\Unit;

use App\Support\Bytes;
use Tests\TestCase;

final class BytesTest extends TestCase
{
    public function testPartOfNamesASharedUnitOnce(): void
    {
        $this->assertSame('2.3 of 3.8 GiB', Bytes::partOf(2.3 * 1024 ** 3, 3.8 * 1024 ** 3));
        $this->assertSame('512 MiB of 4 GiB', Bytes::partOf(512 * 1024 ** 2, 4 * 1024 ** 3));
        // KiB ends in B too.
        $this->assertSame('0 B of 4 KiB', Bytes::partOf(0, 4096));
    }
}
