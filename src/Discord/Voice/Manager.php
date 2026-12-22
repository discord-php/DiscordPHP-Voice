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

namespace Discord\Voice;

use Discord\Discord;
use Discord\Voice\Concerns\InteractsWithDiscord;
use Discord\Voice\Dave\Runtime as DaveRuntime;
use Discord\Voice\Exceptions\Channels\CantJoinMoreThanOneChannelException;
use Discord\Voice\Exceptions\Channels\CantSpeakInChannelException;
use Discord\Voice\Exceptions\Channels\ChannelMustAllowVoiceException;
use Discord\Voice\Exceptions\Channels\EnterChannelDeniedException;
use Discord\Voice\Exceptions\Libraries\LibDaveNotFoundException;
use Discord\Parts\Channel\Channel;
use Discord\Parts\WebSockets\VoiceServerUpdate;
use Discord\Parts\WebSockets\VoiceStateUpdate;
use Discord\Repository\AbstractRepository;
use Discord\WebSockets\Event;
use Discord\WebSockets\VoicePayload;
use Evenement\EventEmitterTrait;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

/**
 * Manages many voice clients for the bot.
 *
 * @requires libopus - Linux | NOT TESTED - WINDOWS
 * @requires FFMPEG - Linux | NOT TESTED - WINDOWS
 * @requires libdave
 *
 * @since 10.19.0
 */
class Manager
{
    use EventEmitterTrait;
    use InteractsWithDiscord;

    /**
     * Listener references keyed by guild ID for cleanup.
     *
     * @var array<string, \Closure>
     */
    protected array $stateListeners = [];

    /**
     * @var array<string, \Closure>
     */
    protected array $serverListeners = [];

    /**
     * Listeners for a voice server change once connected, keyed by guild ID.
     *
     * @var array<string, \Closure>
     */
    protected array $serverChangeListeners = [];

    /**
     * @param Discord               $discord
     * @param array<string, Client> $clients
     *
     * @throws LibDaveNotFoundException if libdave is not available
     */
    public function __construct(
        protected Discord $discord,
        public array $clients = [],
    ) {
        if (! DaveRuntime::isAvailable()) {
            throw LibDaveNotFoundException::fromRuntimeError();
        }
    }

    /**
     * Handles the creation of a new voice client and joins the specified channel.
     *
     * @param \Discord\Parts\Channel\Channel                    $channel
     * @param \Discord\Discord|null                             $discord        Defaults to the client this manager was constructed with.
     * @param array|\Discord\Repository\AbstractRepository|null $voice_sessions `$discord->voice_sessions`, handed to the voice client as given.
     *                                                                          Sessions are read from `$discord->voice_sessions` itself, through {@see VoiceSessions}.
     * @param bool                                              $mute
     * @param bool                                              $deaf
     *
     * @throws \Discord\Voice\Exceptions\Channels\ChannelMustAllowVoiceException
     * @throws \Discord\Voice\Exceptions\Channels\EnterChannelDeniedException
     * @throws \Discord\Voice\Exceptions\Channels\CantJoinMoreThanOneChannelException
     * @throws \Discord\Voice\Exceptions\Channels\CantSpeakInChannelException
     *
     * @return \React\Promise\PromiseInterface
     *
     * @since 8.3.0 `$voice_sessions` is no longer taken by reference, and may be DiscordPHP's voice session repository.
     * @since 8.3.0 `$discord` is optional, so `$discord->voice->joinChannel($channel)` works.
     */
    public function joinChannel(Channel $channel, ?Discord $discord = null, array|AbstractRepository|null $voice_sessions = null, bool $mute = false, bool $deaf = true): PromiseInterface
    {
        $discord ??= $this->discord;
        $deferred = new Deferred();

        try {
            if (! $channel->isVoiceBased()) {
                throw new ChannelMustAllowVoiceException();
            }

            $botperms = $channel->getBotPermissions();

            if (! $botperms->connect) {
                throw new EnterChannelDeniedException();
            }

            if (! $botperms->speak && ! $mute) {
                throw new CantSpeakInChannelException();
            }

            if (isset($this->clients[$channel->guild_id])) {
                throw new CantJoinMoreThanOneChannelException();
            }
        } catch (\Throwable $th) {
            $deferred->reject($th);

            return $deferred->promise();
        }

        // The same as new Client(...)
        $this->clients[$channel->guild_id] = Client::make(
            $this->discord,
            $channel,
            $voice_sessions,
            ['dnsConfig' => $discord->options['dnsConfig']],
            $deaf,
            $mute,
            $deferred,
            $this,
            false
        );

        $stateListener = fn ($state) => $this->stateUpdate($state, $channel);
        $serverListener = fn ($state, Discord $discord) => $this->serverUpdate($state, $channel, $discord, $deferred);

        $this->stateListeners[$channel->guild_id] = $stateListener;
        $this->serverListeners[$channel->guild_id] = $serverListener;

        $discord->on(Event::VOICE_STATE_UPDATE, $stateListener);
        $discord->on(Event::VOICE_SERVER_UPDATE, $serverListener);

        $discord->send(VoicePayload::updateVoiceState($channel->guild_id, $channel->id, $mute, $deaf));

        return $deferred->promise();
    }

    /**
     * Retrieves the voice client for a given guild id.
     *
     * @param string|int $guildId
     *
     * @return \Discord\Voice\Client|null
     */
    public function getClient(string|int|Channel $guildChannelOrId): ?Client
    {
        if ($guildChannelOrId instanceof Channel) {
            $guildChannelOrId = $guildChannelOrId->guild_id;
        }

        if (! isset($this->clients[$guildChannelOrId])) {
            return null;
        }

        return $this->clients[$guildChannelOrId];
    }

    /**
     * Removes the server update listener for a guild, if registered.
     */
    protected function removeServerListener(string|int $guildId): void
    {
        if (isset($this->serverListeners[$guildId])) {
            $this->discord->removeListener(Event::VOICE_SERVER_UPDATE, $this->serverListeners[$guildId]);
            unset($this->serverListeners[$guildId]);
        }
    }

    /**
     * Removes all gateway listeners for a guild.
     */
    protected function removeAllListeners(string|int $guildId): void
    {
        $this->removeServerListener($guildId);

        if (isset($this->stateListeners[$guildId])) {
            $this->discord->removeListener(Event::VOICE_STATE_UPDATE, $this->stateListeners[$guildId]);
            unset($this->stateListeners[$guildId]);
        }

        if (isset($this->serverChangeListeners[$guildId])) {
            $this->discord->removeListener(Event::VOICE_SERVER_UPDATE, $this->serverChangeListeners[$guildId]);
            unset($this->serverChangeListeners[$guildId]);
        }
    }

    /**
     * Follows the connected client to another voice server when Discord moves the call.
     */
    protected function listenForServerChange(string|int $guildId): void
    {
        if (isset($this->serverChangeListeners[$guildId])) {
            return;
        }

        $this->serverChangeListeners[$guildId] = function (VoiceServerUpdate $state) use ($guildId): void {
            if ((string) $state->guild_id === (string) $guildId) {
                $this->getClient($guildId)?->handleVoiceServerChange(['token' => $state->token, 'endpoint' => $state->endpoint]);
            }
        };

        $this->discord->on(Event::VOICE_SERVER_UPDATE, $this->serverChangeListeners[$guildId]);
    }

    /**
     * Handles the voice state update event to update session information for the voice client.
     *
     * @param \Discord\Parts\WebSockets\VoiceStateUpdate $state
     * @param \Discord\Parts\Channel\Channel             $channel
     */
    public function stateUpdate(VoiceStateUpdate $state, Channel $channel): void
    {
        if ($state->guild_id !== $channel->guild_id) {
            return; // This voice state update isn't for our guild.
        }

        if ((string) $state->user_id !== (string) $this->discord->id) {
            return; // Voice state updates are per-user; ignore other users in the guild.
        }

        $client = $this->getClient($channel);
        if (! $client) {
            return; // We might have left the voice channel already.
        }

        $attributes = $state->getRawAttributes();
        if (array_key_exists('channel_id', $attributes) && $attributes['channel_id'] === null) {
            // Someone disconnected the bot. Until it is ready this is an earlier call's news, not this one's.
            if ($client->ready) {
                $client->close();
            }

            return;
        }

        // Someone may have moved the bot. The channel identifies the call's encryption group, and muting names it too.
        if (isset($client->channel, $state->channel_id) && (string) $client->channel->id !== (string) $state->channel_id) {
            $client->channel = $this->discord->getChannel($state->channel_id) ?? $client->channel;
        }

        $client->setData([
            'session' => $state->session_id,
            'deaf' => $state->deaf,
            'mute' => $state->mute,
        ]);

        $this->getLogger()->info('received session id for voice session', ['guild' => $channel->guild_id]);
        VoiceSessions::remember($this->discord, $channel->guild_id, $state->session_id);
    }

    /**
     * Handles the voice server update event to create a new voice client with the provided state.
     *
     * @param \Discord\Parts\WebSockets\VoiceServerUpdate $state
     * @param \Discord\Parts\Channel\Channel              $channel
     * @param \Discord\Discord                            $discord
     * @param \React\Promise\Deferred                     $deferred
     */
    protected function serverUpdate(VoiceServerUpdate $state, Channel $channel, Discord $discord, Deferred $deferred): void
    {
        if ($state->guild_id !== $channel->guild_id) {
            return; // This voice server update isn't for our guild.
        }

        $client = $this->getClient($channel);
        if (! $client) {
            return; // We might have left the voice channel already.
        }

        $this->getLogger()->info('received token and endpoint for voice session', [
            'guild' => $channel->guild_id,
            'token' => '*****',
            'endpoint' => $state->endpoint,
        ]);

        $client->once('ready', function () use (&$client, $deferred, $channel) {
            $this->getLogger()->info('voice manager is ready');
            $this->discord->voice->clients[$channel->guild_id] = $client;
            $this->removeServerListener($channel->guild_id);
            $this->listenForServerChange($channel->guild_id);
            $deferred->resolve($client);
        });
        $client->once('error', function ($e) use ($deferred, $channel) {
            $this->getLogger()->error('error initializing voice manager', ['e' => $e->getMessage()]);
            $this->removeAllListeners($channel->guild_id);
            $deferred->reject($e);
        });
        $client->once('close', function () use ($channel, $deferred) {
            $this->getLogger()->warning('voice manager closed');
            unset($this->discord->voice->clients[$channel->guild_id]);
            VoiceSessions::forget($this->discord, $channel->guild_id);
            $this->removeAllListeners($channel->guild_id);
            $deferred->reject(new \RuntimeException('Voice connection closed before becoming ready.'));
        });

        $client->setData(
            array_merge(
                $client->data,
                [
                'token' => $state->token,
                'endpoint' => $state->endpoint,
                'session' => $client->data['session'] ?? null,
            ],
                ['dnsConfig' => $discord->options['dnsConfig']]
            )
        );
    }
}
