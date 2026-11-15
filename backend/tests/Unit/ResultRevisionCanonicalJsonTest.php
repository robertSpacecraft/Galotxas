<?php

namespace Tests\Unit;

use App\Services\ResultRevisionCanonicalJson;
use PHPUnit\Framework\TestCase;

class ResultRevisionCanonicalJsonTest extends TestCase
{
    public function test_fixed_utf8_bytes_and_digest(): void
    {
        $value = ['z' => ['b' => 2, 'a' => 1], 'schema' => 'v1', 'a' => [null, 0, false, 'á/雪']];
        $this->assertSame('{"a":[null,0,false,"á/雪"],"schema":"v1","z":{"a":1,"b":2}}', ResultRevisionCanonicalJson::encode($value));
        $this->assertSame('bf0ae4a5971f7709dfc19a621c623beb76fb800140710fd9965c2aac18c4bcd0', ResultRevisionCanonicalJson::digest($value));
        $this->assertNotSame(ResultRevisionCanonicalJson::digest([null]), ResultRevisionCanonicalJson::digest([0]));
        $this->assertNotSame(ResultRevisionCanonicalJson::digest([1, 2]), ResultRevisionCanonicalJson::digest([2, 1]));
        $this->assertSame('[]', ResultRevisionCanonicalJson::encode([]));
        $this->assertSame('4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945', ResultRevisionCanonicalJson::digest([]));
        $this->assertSame('{"score":0}', ResultRevisionCanonicalJson::encode(['score' => 0]));
        $this->assertSame('628cb4ead38e34e34a34f78fa4481f2a0ccf8e9139acfae69d79dc997e90e36b', ResultRevisionCanonicalJson::digest(['score' => 0]));
        $this->assertSame('{"score":null}', ResultRevisionCanonicalJson::encode(['score' => null]));
        $this->assertSame('66327fe85b44f9482adb3e5d5c6cf1ca6c7ff2ce2e1892ab8bdd81125b02919b', ResultRevisionCanonicalJson::digest(['score' => null]));
    }

    public function test_floats_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ResultRevisionCanonicalJson::encode(['score' => 1.0]);
    }
}
