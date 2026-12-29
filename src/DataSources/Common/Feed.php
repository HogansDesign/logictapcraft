<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\DataSources\Common;

use RuntimeException;

/**
 * Who a source's data comes from: one provider, asked over whatever it speaks. A feed knows the provider's
 * address and its form, and turns its answer into the clean JSON the rules read. It knows nothing of the
 * cache or the rules. Another provider of the same data is another Feed answering the same shape.
 */
interface Feed
{
    /**
     * The provider's data for one of the source's keys ("copperleaf"), in the source's clean shape.
     *
     * @param int $timeout the longest each request to the provider may take, in seconds: a download of several requests
     *        gives each the whole of it
     * @return array<string, mixed>
     * @throws RuntimeException when the provider can't be had, or answers what can't be trusted whole: never
     *         a partial or an empty answer in its place
     */
    public function download(string $key, int $timeout): array;
}
