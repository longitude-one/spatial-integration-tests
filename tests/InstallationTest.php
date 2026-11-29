<?php

declare(strict_types=1);

use LongitudeOne\SpatialDecoder\Decoder;
use LongitudeOne\SpatialDecoder\DecoderInterface;
use LongitudeOne\SpatialEncoder\Encoder;
use LongitudeOne\SpatialEncoder\EncoderInterface;
use PHPUnit\Framework\TestCase;

final class InstallationTest extends TestCase
{
    public function testBothComponentsLoadTogether(): void
    {
        self::assertTrue(is_subclass_of(Encoder::class, EncoderInterface::class));
        self::assertTrue(is_subclass_of(Decoder::class, DecoderInterface::class));
    }
}
