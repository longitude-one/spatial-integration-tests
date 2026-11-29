<?php

/*
 * This file is part of the LongitudeOne Spatial project.
 *
 * Copyright (c) 2026 Alexandre Tranchant <alexandre.tranchant@gmail.com>
 *
 * See LICENSE for copyright and license information.
 *
 */

declare(strict_types=1);

namespace LongitudeOne\SpatialIntegrationTests\Tests;

use LongitudeOne\SpatialDecoder\Decoder;
use LongitudeOne\SpatialDecoder\DecoderInterface;
use LongitudeOne\SpatialEncoder\Encoder;
use LongitudeOne\SpatialEncoder\EncoderInterface;
use PHPUnit\Framework\TestCase;

final class InstallationTest extends TestCase
{
    /**
     * Both dependencies must load within the same PHP process.
     */
    public function testBothComponentsLoadTogether(): void
    {
        self::assertContains(EncoderInterface::class, class_implements(Encoder::class));
        self::assertContains(DecoderInterface::class, class_implements(Decoder::class));
    }
}
