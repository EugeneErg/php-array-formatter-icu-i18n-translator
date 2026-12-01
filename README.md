# PHP array formatter

PHP array translation files, as Laravel keeps them in `lang/en/*.php`, for
[eugene-erg/icu-i18n-translator](https://github.com/EugeneErg/ICU-i18n-translator).

```bash
composer require eugene-erg/php-array-formatter-icu-i18n-translator
```

```php
use EugeneErg\PhpArrayFormatterIcuI18nTranslator\PhpArrayFormatter;

$translator = new Translator(/* … */, formatters: ['php' => new PhpArrayFormatter()]);

$translator->addFile('php', 'messages', file_get_contents('lang/en/messages.php'), 'en');
file_put_contents('lang/ru/messages.php', $translator->getFile('php', 'messages', 'ru'));
```

```php
<?php

return [
    'welcome' => 'Hello, {name}!',
    'cart' => [
        'items' => '{count, plural, one {# item} other {# items}}',
    ],
];
```

## The file is never executed

A translation file can come from anyone: a translator, an agency, an upload. Including it would run its code. So it is
**parsed** with [nikic/php-parser](https://github.com/nikic/PHP-Parser), and only data is accepted:

- `return [...]` or `return array(...)`, optionally after `declare(strict_types=1);` and comments
- string and integer keys, items without keys (`['Mon', 'Tue']`)
- string literals in single or double quotes, nowdoc, heredoc without variables, and `'a' . 'b'` concatenation
- nested arrays

Anything else is refused with the key and line instead of being run or skipped: a function call, a constant, a
variable inside a string, a statement before `return`, a computed key.

## Writing

The output is formatted like Laravel's own files: short arrays, 4 spaces, single quotes, trailing commas, keys in their
order. PHP reads it back exactly (checked by a test). Pass `strictTypes: true` to add `declare(strict_types=1);`.

## The messages are ICU

Values are ICU messages: `{name}`, `{count, plural, …}`. Laravel's own syntax — `:name` placeholders and
`apple|apples` pluralization — is not converted. In an ICU message `:name` is ordinary text, so a translation provider
may translate or change it. Use this formatter with ICU messages, for example with
[Laravel-icu-i18n-translate](https://github.com/EugeneErg/Laravel-icu-i18n-translate).

## Development

```bash
composer check    # pint --test, phpstan (level max, strict rules) and phpunit
composer coverage
```

## License

MIT
