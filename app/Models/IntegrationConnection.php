<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * One of a company's other tools, reached at the web address the company pasted (module 11).
 *
 * At step 1 that is a Slack or Teams channel, or any tool that takes plain JSON: its kind says
 * which message shape goes to it. A step's action names it by its key, so renaming it or
 * changing its address is a settings change and never a code change.
 *
 * **The address is kept encrypted whole and never shown back**, because a Slack or Teams
 * address is itself the secret: whoever has it can post to the channel.
 */
#[Fillable(['key', 'name', 'adapter', 'address'])]
#[Hidden(['address'])]
class IntegrationConnection extends Model
{
    use BelongsToTenant;

    /** Each kind of connection, in the words the settings screen offers it. */
    public const Kinds = [
        'slack' => 'A Slack channel',
        'teams' => 'A Teams channel, through a Workflows web address',
        'webhook' => 'Another tool that takes plain JSON',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'address' => 'encrypted',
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
     * Any text that came back from a call with this connection's address taken out: a failed
     * connection's message names the whole address, and the record is written once and read by
     * anybody who can open the case.
     */
    public function withoutTheAddress(string $text): string
    {
        $address = (string) $this->address;
        $secret = (string) parse_url($address, PHP_URL_PATH).(($query = parse_url($address, PHP_URL_QUERY)) ? '?'.$query : '');

        return str_replace(
            array_filter([$address, strlen($secret) > 1 ? $secret : null]),
            '[the address]',
            $text,
        );
    }
}
