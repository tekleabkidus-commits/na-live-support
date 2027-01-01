<?php

declare(strict_types=1);

namespace App\Domain\Branding;

use App\Support\Theme\ContrastValidator;
use App\Support\Values\Scalar;
use InvalidArgumentException;

/**
 * One look of a company, as data (Doc 16 FR-01, T-01). The shape is fixed: whatever comes in,
 * from an old version or an import, goes out with every field and with nothing else. A theme
 * changes values and never the layout, so nothing in here is a size, a place or a rule.
 *
 * @phpstan-type Texts array<string, string>
 * @phpstan-type Link array{label: Texts, url: string}
 * @phpstan-type Sender array{name: string, address: string}
 * @phpstan-type Payload array{
 *     company_name: string, product_name: string, logo_light: ?string, logo_dark: ?string, favicon: ?string,
 *     colors: array{primary: string, accent: string, surface: string}, font: string,
 *     login: array{background: 'color'|'image', color: string, image: ?string, scrim: int, welcome: Texts},
 *     email: array{address: Texts, legal: Texts}, copyright: Texts, links: list<Link>,
 *     senders: array{auth: Sender, notifications: Sender, reports: Sender}
 * }
 */
final class ThemePayload
{
    /** The look of the platform itself, from resources/css/design-tokens.css. */
    public const COLORS = ['primary' => '#22211d', 'accent' => '#0a7a5a', 'surface' => '#f4f3f1'];

    public const LOGIN_COLOR = '#eeece6';

    /** B7-S12 L02: four curated pairs. Each one carries the Ethiopic face. */
    public const FONTS = [
        'inter' => "'Inter', 'Noto Sans Ethiopic', ui-sans-serif, system-ui, sans-serif",
        'source' => "'Source Sans 3', 'Noto Sans Ethiopic', ui-sans-serif, system-ui, sans-serif",
        'plex' => "'IBM Plex Sans', 'Noto Sans Ethiopic', ui-sans-serif, system-ui, sans-serif",
        'system' => "ui-sans-serif, system-ui, 'Noto Sans Ethiopic', sans-serif",
    ];

    public const SENDERS = ['auth', 'notifications', 'reports'];

    public const ASSETS = ['logo_light', 'logo_dark', 'favicon'];

    public const MOST_LINKS = 8;

    /** field => the longest text it takes */
    private const LONGEST = [
        'company_name' => 120, 'product_name' => 80, 'login.welcome' => 60, 'email.address' => 300, 'email.legal' => 300, 'copyright' => 160, 'links.label' => 60,
    ];

    /** @return array<string, int> */
    public static function limits(): array
    {
        return self::LONGEST;
    }

    /** @return Payload what a company starts with: the platform's look with its own name on it */
    public static function first(string $company): array
    {
        return self::whole(['company_name' => $company, 'product_name' => $company]);
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return Payload
     */
    public static function whole(array $raw): array
    {
        $colors = self::map($raw['colors'] ?? null);
        $login = self::map($raw['login'] ?? null);
        $email = self::map($raw['email'] ?? null);
        $senders = self::map($raw['senders'] ?? null);
        $font = Scalar::text($raw['font'] ?? '');
        $scrim = is_numeric($login['scrim'] ?? null) ? (int) $login['scrim'] : 0;

        return [
            'company_name' => Scalar::text($raw['company_name'] ?? ''),
            'product_name' => Scalar::text($raw['product_name'] ?? ''),
            'logo_light' => self::id($raw['logo_light'] ?? null),
            'logo_dark' => self::id($raw['logo_dark'] ?? null),
            'favicon' => self::id($raw['favicon'] ?? null),
            'colors' => [
                'primary' => self::hex($colors['primary'] ?? null, self::COLORS['primary']),
                'accent' => self::hex($colors['accent'] ?? null, self::COLORS['accent']),
                'surface' => self::hex($colors['surface'] ?? null, self::COLORS['surface']),
            ],
            'font' => isset(self::FONTS[$font]) ? $font : 'inter',
            'login' => [
                'background' => ($login['background'] ?? null) === 'image' ? 'image' : 'color',
                'color' => self::hex($login['color'] ?? null, self::LOGIN_COLOR),
                'image' => self::id($login['image'] ?? null),
                'scrim' => max(0, min(90, $scrim)),
                'welcome' => self::texts($login['welcome'] ?? null),
            ],
            'email' => ['address' => self::texts($email['address'] ?? null), 'legal' => self::texts($email['legal'] ?? null)],
            'copyright' => self::texts($raw['copyright'] ?? null),
            'links' => self::links($raw['links'] ?? null),
            'senders' => ['auth' => self::sender($senders['auth'] ?? null), 'notifications' => self::sender($senders['notifications'] ?? null), 'reports' => self::sender($senders['reports'] ?? null)],
        ];
    }

    /**
     * One field changed. What cannot be a value of that field is refused here, at once; what may be
     * written down but not published (a pale color, an http link) is the business of ThemeChecks.
     *
     * @param  Payload  $payload
     * @return Payload
     *
     * @throws InvalidArgumentException with a key of `branding.refusal`
     */
    public static function with(array $payload, string $path, mixed $value): array
    {
        $parts = explode('.', $path);
        switch (true) {
            case $path === 'company_name' || $path === 'product_name':
                $payload[$path] = self::text($value, self::LONGEST[$path], empty: false);
                break;
            case $path === 'logo_light' || $path === 'logo_dark' || $path === 'favicon':
                $payload[$path] = self::asset($value);
                break;
            case $path === 'login.image':
                $payload['login']['image'] = self::asset($value);
                $payload['login']['background'] = $payload['login']['image'] === null ? 'color' : 'image';
                break;
            case $path === 'font':
                $payload['font'] = is_string($value) && isset(self::FONTS[$value]) ? $value : throw new InvalidArgumentException('choice');
                break;
            case $path === 'login.background':
                $payload['login']['background'] = $value === 'image' || $value === 'color' ? $value : throw new InvalidArgumentException('choice');
                break;
            case $path === 'login.scrim':
                $payload['login']['scrim'] = is_int($value) && $value >= 0 && $value <= 90 ? $value : throw new InvalidArgumentException('choice');
                break;
            case $path === 'links':
                $payload['links'] = self::checkedLinks($value);
                break;
            default:
                $payload = self::nested($payload, $parts, $path, $value);
        }

        return $payload;
    }

    /**
     * Every field under the name `with()` takes, in an order in which they can be written one after
     * another: a picture turns the background into a picture, so the background comes after it.
     *
     * @param  Payload  $p
     * @return array<string, mixed>
     */
    public static function fields(array $p): array
    {
        $fields = ['company_name' => $p['company_name'], 'product_name' => $p['product_name'], 'logo_light' => $p['logo_light'], 'logo_dark' => $p['logo_dark'], 'favicon' => $p['favicon']];
        foreach ($p['colors'] as $name => $color) {
            $fields['colors.'.$name] = $color;
        }
        $fields += ['font' => $p['font'], 'login.image' => $p['login']['image'], 'login.background' => $p['login']['background'], 'login.color' => $p['login']['color'], 'login.scrim' => $p['login']['scrim']];
        foreach (['login.welcome' => $p['login']['welcome'], 'email.address' => $p['email']['address'], 'email.legal' => $p['email']['legal'], 'copyright' => $p['copyright']] as $path => $texts) {
            foreach ($texts as $language => $text) {
                $fields[$path.'.'.$language] = $text;
            }
        }
        $fields['links'] = $p['links'];
        foreach ($p['senders'] as $purpose => $sender) {
            $fields['senders.'.$purpose.'.name'] = $sender['name'];
            $fields['senders.'.$purpose.'.address'] = $sender['address'];
        }

        return $fields;
    }

    /**
     * The fields in which two looks differ, by their short names ("colors.primary", "links").
     *
     * @param  Payload  $a
     * @param  Payload  $b
     * @return list<string>
     */
    public static function differences(array $a, array $b): array
    {
        [$left, $right] = [self::flat($a), self::flat($b)];

        return array_values(array_filter(array_keys($left), static fn (string $key): bool => $left[$key] !== $right[$key]));
    }

    /**
     * @param  Payload  $p
     * @return array<string, mixed>
     */
    private static function flat(array $p): array
    {
        return [
            'company_name' => $p['company_name'], 'product_name' => $p['product_name'], 'logo_light' => $p['logo_light'], 'logo_dark' => $p['logo_dark'], 'favicon' => $p['favicon'],
            'colors.primary' => $p['colors']['primary'], 'colors.accent' => $p['colors']['accent'], 'colors.surface' => $p['colors']['surface'], 'font' => $p['font'],
            'login.background' => [$p['login']['background'], $p['login']['background'] === 'image' ? [$p['login']['image'], $p['login']['scrim']] : $p['login']['color']],
            'login.welcome' => array_filter($p['login']['welcome']), 'email.address' => array_filter($p['email']['address']), 'email.legal' => array_filter($p['email']['legal']),
            'copyright' => array_filter($p['copyright']), 'links' => $p['links'],
            'senders.auth' => $p['senders']['auth'], 'senders.notifications' => $p['senders']['notifications'], 'senders.reports' => $p['senders']['reports'],
        ];
    }

    /**
     * @param  Payload  $payload
     * @return list<string> every picture this look needs
     */
    public static function assetsOf(array $payload): array
    {
        return array_values(array_filter([$payload['logo_light'], $payload['logo_dark'], $payload['favicon'], $payload['login']['background'] === 'image' ? $payload['login']['image'] : null]));
    }

    /**
     * @param  Payload  $payload
     * @param  list<string>  $parts
     * @return Payload
     */
    private static function nested(array $payload, array $parts, string $path, mixed $value): array
    {
        [$head, $second, $third] = [$parts[0], $parts[1] ?? '', $parts[2] ?? ''];
        $language = $head === 'copyright' ? $second : $third;
        $depth = count($parts);

        if ($head === 'colors' && $depth === 2 && isset(self::COLORS[$second])) {
            $payload['colors'][$second] = self::color($value);
        } elseif ($path === 'login.color') {
            $payload['login']['color'] = self::color($value);
        } elseif ($head === 'login' && $second === 'welcome' && self::isLanguage($language)) {
            $payload['login']['welcome'][$language] = self::text($value, self::LONGEST['login.welcome']);
        } elseif ($head === 'email' && ($second === 'address' || $second === 'legal') && self::isLanguage($language)) {
            $payload['email'][$second][$language] = self::text($value, self::LONGEST['email.'.$second], lines: $second === 'address');
        } elseif ($head === 'copyright' && $depth === 2 && self::isLanguage($language)) {
            $payload['copyright'][$language] = self::text($value, self::LONGEST['copyright']);
        } elseif ($head === 'senders' && in_array($second, self::SENDERS, true) && $third === 'name' && $depth === 3) {
            $payload['senders'][$second]['name'] = self::text($value, 80);
        } elseif ($head === 'senders' && in_array($second, self::SENDERS, true) && $third === 'address' && $depth === 3) {
            $address = strtolower(self::text($value, 190));
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException('email');
            }
            $payload['senders'][$second]['address'] = $address;
        } else {
            throw new InvalidArgumentException('field');
        }

        return $payload;
    }

    /** @return list<Link> */
    private static function checkedLinks(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('field');
        }
        if (count($value) > self::MOST_LINKS) {
            throw new InvalidArgumentException('too_many_links');
        }
        $links = [];
        foreach ($value as $link) {
            $labels = [];
            foreach (self::map(is_array($link) ? $link['label'] ?? null : null) as $language => $label) {
                if (self::isLanguage((string) $language)) {
                    $labels[(string) $language] = self::text($label, self::LONGEST['links.label']);
                }
            }
            $links[] = ['label' => $labels, 'url' => self::text(is_array($link) ? $link['url'] ?? '' : '', 500)];
        }

        return $links;
    }

    private static function text(mixed $value, int $longest, bool $empty = true, bool $lines = false): string
    {
        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException('field');
        }
        $text = trim(str_replace("\r\n", "\n", (string) $value));
        if (! $lines) {
            $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        }
        // What reads the text backwards or hides in it has no place in a name (SEC-02).
        if (! mb_check_encoding($text, 'UTF-8') || preg_match('/[\x00-\x09\x0B-\x1F\x7F]|[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text) === 1) {
            throw new InvalidArgumentException('characters');
        }
        if ($text === '' && ! $empty) {
            throw new InvalidArgumentException('empty');
        }
        if (mb_strlen($text) > $longest) {
            throw new InvalidArgumentException('too_long');
        }

        return $text;
    }

    private static function color(mixed $value): string
    {
        try {
            return ContrastValidator::normalize(Scalar::text($value));
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('color');
        }
    }

    private static function asset(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (self::id($value) ?? throw new InvalidArgumentException('field'));
    }

    private static function hex(mixed $value, string $else): string
    {
        try {
            return ContrastValidator::normalize(Scalar::text($value));
        } catch (InvalidArgumentException) {
            return $else;
        }
    }

    private static function id(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $value) === 1 ? $value : null;
    }

    private static function isLanguage(string $code): bool
    {
        return preg_match('/^[a-z]{2,3}$/', $code) === 1;
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return Texts */
    private static function texts(mixed $value): array
    {
        $texts = [];
        foreach (self::map($value) as $language => $text) {
            if (self::isLanguage((string) $language) && is_string($text)) {
                $texts[(string) $language] = $text;
            }
        }
        ksort($texts);

        return $texts;
    }

    /** @return list<Link> */
    private static function links(mixed $value): array
    {
        $links = [];
        foreach (self::map($value) as $link) {
            if (is_array($link)) {
                $links[] = ['label' => self::texts($link['label'] ?? null), 'url' => Scalar::text($link['url'] ?? '')];
            }
        }

        return array_slice($links, 0, self::MOST_LINKS);
    }

    /** @return Sender */
    private static function sender(mixed $value): array
    {
        $sender = self::map($value);

        return ['name' => Scalar::text($sender['name'] ?? ''), 'address' => Scalar::text($sender['address'] ?? '')];
    }
}
