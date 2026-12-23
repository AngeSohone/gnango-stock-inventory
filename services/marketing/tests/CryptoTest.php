<?php

declare(strict_types=1);

namespace Gnango\Marketing\Tests;

use Gnango\Kernel\Clock\FixedClock;
use Gnango\Marketing\Infrastructure\HmacSigner;
use Gnango\Marketing\Infrastructure\SecretBoxFactory;
use Gnango\Marketing\Infrastructure\SodiumSealer;
use Gnango\Marketing\Infrastructure\SodiumSecretBox;
use Gnango\Marketing\Infrastructure\Wiring;
use PHPUnit\Framework\TestCase;

final class CryptoTest extends TestCase
{
    public function testTokensAreSealedAndOpenedWithAnyOfTheKeys(): void
    {
        $old = base64_encode(random_bytes(32));
        $new = base64_encode(random_bytes(32));
        $sealedWithOld = (new SodiumSecretBox([$old]))->seal('EAAB-token');
        self::assertNotSame('EAAB-token', $sealedWithOld);
        self::assertStringNotContainsString('EAAB', $sealedWithOld);

        $rotated = new SodiumSecretBox([$new, $old]);
        self::assertSame('EAAB-token', $rotated->open($sealedWithOld), 'a stored secret opens with an older key');
        self::assertNotSame($sealedWithOld, $rotated->seal('EAAB-token'));
        self::assertNull((new SodiumSecretBox([$new]))->open($sealedWithOld), 'a removed key cannot open it');
        self::assertNull($rotated->open('not base64!'));
        self::assertNull($rotated->open(base64_encode('short')));
    }

    public function testTheDevelopmentKeyIsRefusedInProduction(): void
    {
        self::assertSame('x', SecretBoxFactory::create('', 'dev')->open(SecretBoxFactory::create('', 'test')->seal('x')));
        foreach ([['', 'prod'], [SodiumSecretBox::DEV_KEY, 'prod']] as [$keys, $env]) {
            try {
                SecretBoxFactory::create($keys, $env);
                self::fail('refused');
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertNotNull(SecretBoxFactory::create(base64_encode(random_bytes(32)), 'prod'));
        $this->expectException(\RuntimeException::class);
        Wiring::stateKey('', 'prod');
    }

    public function testASealedGrantOnlyOpensWithinItsLifetime(): void
    {
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $sealer = new SodiumSealer('a-state-key', $clock);
        $sealed = $sealer->seal('user-token');
        self::assertSame('user-token', $sealer->open($sealed, 600));
        $clock->advance('+11 minutes');
        self::assertNull($sealer->open($sealed, 600));
        self::assertSame('user-token', $sealer->open($sealed, 3600));
        self::assertNull((new SodiumSealer('another-key', $clock))->open($sealed, 3600));
        self::assertNull($sealer->open('garbage', 600));
    }

    public function testASignedValueCannotBeForgedTamperedWithOrKeptTooLong(): void
    {
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $signer = new HmacSigner('a-state-key', $clock);
        $token = $signer->sign(['k' => 'state', 'shop' => 's1'], 600);
        self::assertEquals(['k' => 'state', 'shop' => 's1', 'exp' => $clock->now()->getTimestamp() + 600], $signer->verify($token));

        [$body, $mac] = explode('.', $token);
        $forged = rtrim(strtr(base64_encode((string) json_encode(['k' => 'state', 'shop' => 's2', 'exp' => $clock->now()->getTimestamp() + 600])), '+/', '-_'), '=');
        self::assertNull($signer->verify($forged.'.'.$mac));
        self::assertNull($signer->verify($body.'.'.strrev($mac)));
        self::assertNull($signer->verify($body));
        self::assertNull($signer->verify(''));
        self::assertNull((new HmacSigner('another-key', $clock))->verify($token));
        $clock->advance('+601 seconds');
        self::assertNull($signer->verify($token));
    }
}
