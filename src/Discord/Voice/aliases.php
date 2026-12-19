<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP project.
 *
 * Copyright (c) 2015-2022 David Cole <david.cole1340@gmail.com>
 * Copyright (c) 2020-present Valithor Obsidion <valithor@discordphp.org>
 * Copyright (c) 2025-present Alexandre Candeias (Sky) <sky@discordphp.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

/*
 * Names that earlier releases shipped for classes that have since moved.
 *
 * Composer loads this file eagerly (see `autoload.files` in composer.json), as
 * DiscordPHP does with its own `functions.php`, so the old names resolve before
 * anything uses them: `instanceof`, type hints and `catch` blocks that name an
 * old class keep working even when no code has autoloaded it by that name.
 *
 * Each old name is deprecated: use the class it points to.
 */

// @since 8.2.0 Voice gateway and RTP transport moved out of Discord\Voice\Client.
\class_alias(\Discord\Voice\Gateway\WS::class, 'Discord\Voice\Client\WS');
\class_alias(\Discord\Voice\Rtp\UDP::class, 'Discord\Voice\Client\UDP');
\class_alias(\Discord\Voice\Rtp\Packet::class, 'Discord\Voice\Client\Packet');
\class_alias(\Discord\Voice\Rtp\RtpHeader::class, 'Discord\Voice\Client\RtpHeader');
\class_alias(\Discord\Voice\Rtp\HeaderValuesEnum::class, 'Discord\Voice\Client\HeaderValuesEnum');
\class_alias(\Discord\Voice\Receive\User::class, 'Discord\Voice\Client\User');

// @since 8.2.0 Ogg container parsing moved to Discord\Voice\Ogg.
\class_alias(\Discord\Voice\Ogg\OggPage::class, 'Discord\Voice\OggPage');
\class_alias(\Discord\Voice\Ogg\OggStream::class, 'Discord\Voice\OggStream');
\class_alias(\Discord\Voice\Ogg\OpusHead::class, 'Discord\Voice\OpusHead');
\class_alias(\Discord\Voice\Ogg\OpusTags::class, 'Discord\Voice\OpusTags');
\class_alias(\Discord\Voice\Ogg\Buffer::class, 'Discord\Voice\Helpers\Buffer');

// Byte buffers moved out of Discord\Voice\Helpers.
// Discord\Voice\Helpers\ByteBuffer\BufferArrayAccessTrait stays a file of its own: it is a trait.
\class_alias(\Discord\Voice\ByteBuffer\FormatPackEnum::class, 'Discord\Voice\Helpers\FormatPackEnum');
\class_alias(\Discord\Voice\ByteBuffer\AbstractBuffer::class, 'Discord\Voice\Helpers\ByteBuffer\AbstractBuffer');
\class_alias(\Discord\Voice\ByteBuffer\Buffer::class, 'Discord\Voice\Helpers\ByteBuffer\Buffer');
\class_alias(\Discord\Voice\ByteBuffer\ReadableBuffer::class, 'Discord\Voice\Helpers\ByteBuffer\ReadableBuffer');
\class_alias(\Discord\Voice\ByteBuffer\WriteableBuffer::class, 'Discord\Voice\Helpers\ByteBuffer\WriteableBuffer');
