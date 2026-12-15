<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * One of a company's other tools, reached at the web address the company pasted (module 11).
 *
 * A Slack or Teams channel, or any tool that takes plain JSON, is posted to: its kind says which
 * message shape goes to it. A helpdesk is asked to open a ticket and later to close it (step 2):
 * it signs in, and its ticket settings say how its tool lays out a ticket. A step's action
 * names it by its key and gives only the words, so renaming it, changing its address or moving
 * to another helpdesk is a settings change and never a code change.
 *
 * **The address and the sign-in are kept encrypted and never shown back**, because a Slack or
 * Teams address is itself the secret, and a helpdesk's sign-in opens its tickets to anybody.
 *
 * The ticket settings, checked by the screen as they are saved:
 * `open` and `close`, the JSON each call sends, with `{{ ticket.title }}`, `{{ ticket.details }}`
 * and `{{ ticket.number }}` where the words go; `number_at`, where the new ticket's number sits
 * in the reply, such as `ticket.id`; `close_method` and `close_address`, the address holding
 * `{{ ticket.number }}`.
 */
#[Fillable(['key', 'name', 'adapter', 'address', 'credentials', 'ticket_settings'])]
#[Hidden(['address', 'credentials', 'inbound_key_hash'])]
class IntegrationConnection extends Model
{
    use BelongsToTenant;

    /** Each kind of connection, in the words the settings screen offers it. */
    public const Kinds = [
        'slack' => 'A Slack channel',
        'teams' => 'A Teams channel, through a Workflows web address',
        'webhook' => 'Another tool that takes plain JSON',
        'helpdesk' => 'A helpdesk, which opens and closes tickets',
    ];

    /**
     * Only a helpdesk signs in, lays out tickets or calls us back. A connection changed to
     * another kind drops all three, so a sign-in never goes with a post to a channel.
     */
    protected static function booted(): void
    {
        static::saving(function (IntegrationConnection $connection): void {
            if ($connection->adapter !== 'helpdesk') {
                $connection->credentials = null;
                $connection->ticket_settings = null;
                $connection->inbound_key_hash = null;
            }
        });
    }

    /**
     * Make the key this helpdesk calls us with (step 3), and give it back this once: only its
     * SHA-256 is kept, as a leaver's link's is. A new one stops the one before.
     */
    public function makeAKey(): string
    {
        $key = Str::random(48);

        $this->forceFill(['inbound_key_hash' => hash('sha256', $key)])->save();

        return $key;
    }

    /**
     * The helpdesk calling with this key, found only inside the company the address names, so
     * another company's key finds nothing. No company in scope, on the platform's own address,
     * is answered as a key that opens nothing, as a link is.
     */
    public static function calling(?string $key): ?self
    {
        if ($key === null || $key === '' || TenantContext::id() === null) {
            return null;
        }

        // Only a helpdesk has a key: the database refuses one on any other kind.
        return self::query()->where('inbound_key_hash', hash('sha256', $key))->first();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'address' => 'encrypted',
            'credentials' => 'encrypted:array',
            'ticket_settings' => 'array',
        ];
    }

    /**
     * The one public IP an address may be called at, checked when it is saved and again before
     * every call, and the IP the call is then pinned to.
     *
     * **Without this, a pasted address makes our server call itself**: our own database, a
     * machine on the same private network, or the cloud's metadata address that hands out its
     * keys. So only `https` is taken, and every IP the name points to must be public.
     * Checked again at the call, because a name can be pointed somewhere else after it was
     * saved; the call is then made to the IP checked here and not to a fresh lookup, so the
     * name cannot change in between.
     *
     * ponytail: IPv4 only, as PHP's own lookup gives it. A tool reached only over IPv6 is
     * refused as not found; look the name up both ways if a client ever has one.
     *
     * @throws InvalidArgumentException with a sentence for the company to read
     */
    public static function publicIpOf(string $address): string
    {
        $parts = parse_url(trim($address));

        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            throw new InvalidArgumentException('Only a web address starting with https:// can be used.');
        }

        // Checked as it will be called. The call drops anything in curly brackets before it
        // goes, so `https://theirs{@ours#}/` reads here as ours and is sent to theirs, with
        // the sign-in. A name and "@" before the server is read differently by different
        // tools too, and no tool we call needs one.
        if (str_contains($address, '{') || str_contains($address, '}') || isset($parts['user'])) {
            throw new InvalidArgumentException('Paste the address as your tool gives it, with no curly brackets and no name and @ before the server.');
        }

        // A name spelled as no server's is, such as one starting with a dash, is not looked up:
        // cURL reads a leading dash in the pin below as "remove", and would look it up itself.
        $ips = filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            ? false
            : gethostbynamel($parts['host']);

        if ($ips === false || $ips === []) {
            throw new InvalidArgumentException('We could not find this address. Check it was pasted whole.');
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
                throw new InvalidArgumentException('This address points inside a private network, which we never call.');
            }
        }

        return $ips[0];
    }

    /** Where the address goes, without the part that is secret: `hooks.slack.com`. */
    public function goesTo(): string
    {
        return (string) parse_url((string) $this->address, PHP_URL_HOST);
    }

    /**
     * Any text that came back from a call with this connection's address and sign-in taken out:
     * a failed connection's message names the whole address, a tool may repeat back what it was
     * sent, and the record is written once and read by anybody who can open the case.
     *
     * The sign-in goes as written, as a token without the word before it, and as a user and
     * password are sent, encoded together; each also as JSON may escape it.
     * ponytail: a part shorter than four characters is left, such as Freshservice's "X" for a
     * password: taking out every X would garble the answer and hide no secret.
     */
    public function withoutItsSecrets(string $text): string
    {
        $address = (string) $this->address;
        $secret = (string) parse_url($address, PHP_URL_PATH).(($query = parse_url($address, PHP_URL_QUERY)) ? '?'.$query : '');

        $text = str_replace(
            array_filter([$address, strlen($secret) > 1 ? $secret : null]),
            '[the address]',
            $text,
        );

        $signIn = (array) $this->credentials;
        // A token goes whole and without the word before it, such as "Bearer".
        $parts = [$signIn['secret'] ?? '', Str::afterLast((string) ($signIn['secret'] ?? ''), ' '), $signIn['user'] ?? ''];

        if (isset($signIn['user'])) {
            $parts[] = base64_encode($signIn['user'].':'.($signIn['secret'] ?? ''));
        }

        $parts = array_filter(array_map('strval', $parts), fn (string $part): bool => strlen($part) >= 4);
        // And as a JSON answer may write it back, with "/" as "\/", as PHP's own JSON does.
        $parts = array_unique([...$parts, ...str_replace('/', '\/', $parts)]);
        // The longest first, so a part inside another goes with it.
        usort($parts, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return str_replace($parts, '[the sign-in]', $text);
    }
}
