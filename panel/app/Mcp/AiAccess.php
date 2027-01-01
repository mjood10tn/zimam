<?php

namespace App\Mcp;

use App\Github\Feature;
use App\Mcp\OAuth\SigningKeys;
use App\Models\AiConnection;
use App\Models\AiRequest;
use App\Models\Site;
use App\Settings\PanelSettings;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use LogicException;

/** AI access over MCP: the switch, off until the owner turns it on, and disconnecting tools (D1, D9). */
class AiAccess
{
    /** Tools connected at once (D9). */
    public const MAX_TOOLS = 20;

    public function __construct(private PanelSettings $settings) {}

    public function enabled(): bool
    {
        return $this->settings->aiAccess();
    }

    /**
     * Why it can't be turned on, or null. The request says whether the panel
     * has HTTPS, not APP_URL: the installer writes an https APP_URL before
     * any certificate exists.
     */
    public function blocker(): ?string
    {
        return request()->isSecure() ? null : __('zimam.ai.blocker.https');
    }

    /** The address the owner gives an AI tool. */
    public function url(): string
    {
        return url('mcp');
    }

    public function turnOn(): void
    {
        if (($blocker = $this->blocker()) !== null) {
            throw new LogicException($blocker);
        }
        SigningKeys::ensure();
        $this->settings->setAiAccess(true);
    }

    /** Off disconnects every tool, so turning it on again brings none back. */
    public function turnOff(): void
    {
        DB::transaction(function (): void {
            $this->settings->setAiAccess(false);
            $this->disconnectAll();
        });
    }

    /** Whether a tool may connect a private repository to a site it is setting up without asking: the owner's option. */
    public function connectsPrivateUnasked(): bool
    {
        return Feature::available() && $this->settings->aiPrivateRepositories();
    }

    /** Never on while AI access is off: it would count from the next time that is turned on. */
    public function setConnectsPrivateUnasked(bool $on): void
    {
        DB::transaction(fn () => $this->settings->setAiPrivateRepositories($on && $this->enabled()));
    }

    /** Cuts the tool off at once: its client, its tokens, its open requests and its sites' setup. */
    public function disconnect(AiConnection $c): void
    {
        DB::transaction(function () use ($c): void {
            $c->update(['disconnected_at' => $c->disconnected_at ?? now()]);

            Passport::client()->newQuery()->whereKey($c->oauth_client_id)->update(['revoked' => true]);
            $this->revokeTokens($c);

            $c->requests()->where('status', AiRequest::OPEN)->update(['status' => AiRequest::ENDED]);
            Site::where('ai_setup_connection_id', $c->id)->update(['ai_setup_connection_id' => null]);
        });
    }

    /** Ends what the tool signed in with before: its access and refresh tokens, and a code it hasn't used yet. */
    public function revokeTokens(AiConnection $c): void
    {
        $tokens = Passport::token()->newQuery()->where('client_id', $c->oauth_client_id);
        Passport::refreshToken()->newQuery()->whereIn('access_token_id', (clone $tokens)->select('id'))->update(['revoked' => true]);
        $tokens->update(['revoked' => true]);
        Passport::authCode()->newQuery()->where('client_id', $c->oauth_client_id)->update(['revoked' => true]);
    }

    /** Sets the tool's boxes, and ends the open requests of every row that has no Write now (D6). */
    public function setPermissions(AiConnection $c, Permissions $new): void
    {
        DB::transaction(function () use ($c, $new): void {
            $c->update(['permissions' => $new->toArray()]);

            $lost = array_filter(ToolCatalog::TOOLS, fn (array $tool): bool => ! $new->allows($tool[0], Access::Write));
            $c->requests()->where('status', AiRequest::OPEN)->whereIn('tool', array_keys($lost))->update(['status' => AiRequest::ENDED]);
        });
    }

    /** Every tool, and what the owner let them all do unasked: the next one starts without it. */
    public function disconnectAll(): void
    {
        $this->settings->setAiPrivateRepositories(false);
        AiConnection::connected()->get()->each($this->disconnect(...));
    }

    /**
     * For a restored database (D3): what a backup holds can't be trusted to
     * match its tools, so nothing in it signs in again, no request waits, no
     * site is in setup, whichever tool it names or none, and a private
     * repository asks again.
     */
    public function cutOffAll(): void
    {
        DB::transaction(function (): void {
            $this->disconnectAll();
            foreach ([Passport::client(), Passport::token(), Passport::refreshToken(), Passport::authCode()] as $model) {
                $model->newQuery()->update(['revoked' => true]);
            }
            AiRequest::where('status', AiRequest::OPEN)->update(['status' => AiRequest::ENDED]);
            Site::whereNotNull('ai_setup_connection_id')->update(['ai_setup_connection_id' => null]);
        });
    }
}
