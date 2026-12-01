<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use PHPUnit\Framework\Assert;
use RuntimeException;

final class CanonicalIdentityScenarios
{
    private static int $checks = 0;

    private static function same(mixed $actual, mixed $expected): void
    {
        ++self::$checks;
        if (class_exists(Assert::class)) {
            Assert::assertSame($expected, $actual);
        } elseif ($actual !== $expected) {
            throw new RuntimeException(sprintf('Expected %s, got %s', var_export($expected, true), var_export($actual, true)));
        }
    }

    public static function run(): int
    {
        self::$checks = 0;
        // Golden digests computed independently with Python hashlib.sha256 and struct.pack('>I', length).
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        foreach ([
            ['a', 'bc', 'b5b147eed3f5fe4ab788c03cfb45fc92f2e5c6dac8ad2d73cf558b947316bfc9'],
            ['ab', 'c', 'e7e2e725f49106a9f2c9feaf4a06e8099362c15868dcda2c968dd60a4dccc653'],
            ["\x00\xff", "\xfe\x00", '4e1c649238ac91dfcc654994f01c1ab0a6ef7de3ab18296528b5423ebd71dc2b'],
            ['A', 'bc', '715a8610e0244a9ff12c0b8df058d178c8c4d953adb1f8bcad6cb3aee230325f'],
            ['a', 'BC', 'f2b61d5912a9a42ed53191febbd77e1303332dc25ede2bf5b12fa0982cee17ea'],
            [' a ', ' bc ', 'e73d2bbab407e68d7a3ca423f3bd9e0a4a420eae369cb05c0c7bd457ac21ec66'],
            ['a', "\0", '965369ff4b5e0d9b9a688fdb605faae2bfa7c172a3dd972a5d729225f9eac640'],
            ["\0", 'a', '3e4fa512002ac4e69a7c6e321f1d388882d28aa09a7df8127ee493725ec6fa42'],
            ['1', '01', 'b1dba0a99f152538964b85e760b02d6f7b93bbfe8d18ce8c1b6296fcf6b3f3ff'],
            [str_repeat('x', 255), str_repeat('y', 256), '998bede1bfb8ae41ba7408ed852c1d5a8e60a3ef69f12389ab3c3910543159c6'],
            [str_repeat('x', 256), str_repeat('y', 255), '368cbb18caa6ca590c55ff1ef38b942d98eedaf51081c8512eddc268438565f5'],
            [str_repeat($bytes, 4), str_repeat(strrev($bytes), 4), '0e75e00540b76306489be110c5e7e3e54ee4305dce7491e40eeb60cb197d9b3a'],
            [str_repeat('x', 1024), str_repeat('y', 1024), 'de94b4b428e904f93484672ddc736089320fb405fdcc44261629690763765cc0'],
        ] as [$namespace, $key, $expected]) {
            self::same(BucketKey::from($namespace, $key)->digest, $expected);
        }

        $max = 4503599627370495;
        foreach ([
            [new FixedWindowPolicy(5, 60000), 'af04ee6e85bbe010ceea6438b310dc9a56591cea03a29608adfdd4daae10708c'],
            [new SlidingWindowLogPolicy(5, 60000), 'fd0c6287ae422ad6d5ab4e3061eaa0c5ac25188c5acf2f8114ffebe3e5177342'],
            [new SlidingWindowCounterPolicy(5, 60000), '8b1897df4dd296bdc6ba17e23a2f219aaa6532aaddf0b6add2ab50ae875a804d'],
            [new GcraPolicy(10, 3, 1000), '6d14100991f3f14a3a347f20ef84bd1b98a3c85d8e51da38449c3f118db9329e'],
            [new SlidingWindowCounterPolicy($max, 1), '58eae2716d494d464dc50848bbbae06a6a5f02bbb39995397ae4641115fcf90c'],
            [new GcraPolicy(1, $max, $max), 'b07e1a5da8d9fa25f56fbf96fa51b6c0c17e42dacbf6ab4e2492b2fdceb0454d'],
            [new TokenBucketPolicy(10, 3, 1000), 'fc1a12e070ac46bacf63e88ff58a6f9d47fc9676626eea108b9d30dc838c663e'],
            [new FixedWindowPolicy($max, 1), 'ee48f59d74c76bf0cd7339ba3f934fb210e282aecb8e21ef2ad4a60cc171b24f'],
            [new SlidingWindowLogPolicy(1, $max), '23ee7855f716003e8c1cb240330e32f1d2c1ddf71749ecd9a3aa1da42f795793'],
            [new TokenBucketPolicy(1, $max, $max), 'd86052fe6b5a6923eb56f810f80f335bc228649c902341be3b4ed11d020732f9'],
            [new TokenBucketPolicy($max, 1, 1), 'b306199b3677518a48368f78ab7f322c60aad82071b294245ad6a314a42b8635'],
            [new FixedWindowPolicy(1, 1), '05ea0e21ce11b23b2d51bf2fe6a01d6240c01d5f8a02100f29c059d73c75f29c'],
            [new SlidingWindowLogPolicy(1, 1), 'b39a9900da90bc386f3902b88f512ff7d892045f81d9ea8636de8b63b25bacef'],
            [new TokenBucketPolicy(1, 1, 1), '81b34fe7e24d05c7eddcc7f7690ab2218c71456f5001b877e86f62efd0f33133'],
        ] as [$policy, $expected]) {
            self::same($policy->fingerprint, $expected);
            self::same((clone $policy)->fingerprint, $expected);
        }

        return self::$checks;
    }
}
