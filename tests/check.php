<?php

// The rules of Zrzur for what a bot sends, as they stand in its own source: core/models (components.rs, messages.rs, applications.rs).
// Used by the pretended Zrzur and by the tests, so that something the real one would refuse is refused here too.

function rule(bool $fine, string $why): void
{
    if (! $fine) {
        throw new DomainException($why);
    }
}

function text(string $what, mixed $text, int $min, int $max, bool $line = true): void
{
    rule(is_string($text) && mb_check_encoding($text, 'UTF-8'), "$what is no text");
    rule(mb_strlen($text) >= $min && mb_strlen($text) <= $max, "$what must be $min-$max characters, not ".mb_strlen($text));
    rule(preg_match($line ? '/[\x00-\x1F\x7F]/' : '/[\x00-\x09\x0B-\x1F\x7F]/', $text) !== 1, "$what holds control characters");
}

function only(array $given, array $known, string $what): void
{
    rule(array_diff(array_keys($given), $known) === [], "$what has unknown parts: ".implode(', ', array_diff(array_keys($given), $known)));
}

function check_component(array $one, array &$seen): void
{
    $kind = $one['type'] ?? '';
    if ($kind === 'Button') {
        only($one, ['type', 'style', 'label', 'custom_id', 'url', 'disabled'], 'button');
        rule(in_array($one['style'], ['Primary', 'Secondary', 'Success', 'Danger', 'Link'], true), 'button style');
        text('button label', $one['label'] ?? null, 1, 80);
        if ($one['style'] === 'Link') {
            text('url', $one['url'] ?? null, 1, 512);
            rule(! isset($one['custom_id']) && preg_match('~^https?://\S+$~', $one['url']) === 1, 'link button');

            return;
        }
        rule(! isset($one['url']), 'only links have an url');
    } elseif ($kind === 'StringSelect') {
        only($one, ['type', 'custom_id', 'options', 'placeholder', 'min_values', 'max_values', 'disabled'], 'select');
        rule(count($one['options']) >= 1 && count($one['options']) <= 25, 'needs 1-25 options');
        foreach ($one['options'] as $option) {
            text('option label', $option['label'], 1, 100);
            text('option value', $option['value'], 1, 100);
            isset($option['description']) && text('option description', $option['description'], 1, 100);
        }
        rule(count(array_unique(array_column($one['options'], 'value'))) === count($one['options']), 'duplicate option value');
    } else {
        rule(false, "component $kind");
    }
    text('custom_id', $one['custom_id'] ?? null, 1, 100);
    rule(! isset($seen[$one['custom_id']]), 'duplicate custom_id '.$one['custom_id']);
    $seen[$one['custom_id']] = true;
}

function check_message(array $message, bool $new, bool $channel = false): void
{
    only($message, ['content', 'embeds', 'components', 'ephemeral', 'flags', ...($new && $channel ? ['masquerade'] : [])], 'message');
    isset($message['masquerade']) && only($message['masquerade'], ['name'], 'masquerade');
    isset($message['masquerade']) && text('masquerade name', $message['masquerade']['name'], 1, 32);
    // Editing a message of a channel refuses an empty text, all others take it.
    isset($message['content']) && text('content', $message['content'], $channel && ! $new ? 1 : 0, 2000, false);
    rule(count($message['embeds'] ?? []) <= 10, 'too many embeds');
    $sum = mb_strlen($message['content'] ?? '');
    foreach ($message['embeds'] ?? [] as $embed) {
        only($embed, ['title', 'description', 'url', 'colour', 'fields', 'footer', 'timestamp', 'image_url'], 'embed');
        isset($embed['title']) && text('embed title', $embed['title'], 1, 256);
        isset($embed['description']) && text('embed description', $embed['description'], 1, 4096, false);
        isset($embed['image_url']) && rule(preg_match('~^https?://[^/\s]\S*$~i', $embed['image_url']) === 1 && mb_strlen($embed['image_url']) <= 2048, 'embed image');
        isset($embed['colour']) && rule(preg_match('/^#[0-9A-F]{6}$/i', $embed['colour']) === 1, 'embed colour');
        rule(count($embed['fields'] ?? []) <= 25, 'too many fields');
        $sum += mb_strlen(($embed['title'] ?? '').($embed['description'] ?? '').($embed['footer']['text'] ?? ''));
        foreach ($embed['fields'] ?? [] as $field) {
            text('field name', $field['name'], 1, 256);
            text('field value', $field['value'], 1, 1024, false);
            $sum += mb_strlen($field['name'].$field['value']);
        }
    }
    rule($sum <= 6000, 'message too long');
    rule(count($message['components'] ?? []) <= 5, 'too many rows');
    $seen = [];
    foreach ($message['components'] ?? [] as $row) {
        rule($row['type'] === 'ActionRow' && array_is_list($row['components']), 'only rows here');
        $selects = count(array_filter($row['components'], fn ($one) => $one['type'] !== 'Button'));
        rule(count($row['components']) >= 1 && count($row['components']) <= ($selects > 0 ? 1 : 5), 'a row holds 1-5 buttons or one menu');
        foreach ($row['components'] as $one) {
            check_component($one, $seen);
        }
    }
    rule(! $new || trim($message['content'] ?? '') !== '' || ($message['embeds'] ?? []) !== [] || ($message['components'] ?? []) !== [], 'empty message');
}

/** The answer to an interaction, by its kind. */
function check_answer(array $answer, string $kind): void
{
    $may = ['Command' => ['Message', 'DeferredMessage', 'Modal'], 'Component' => ['Message', 'DeferredMessage', 'UpdateMessage', 'DeferredUpdate', 'Modal'], 'ModalSubmit' => ['Message', 'DeferredMessage', 'UpdateMessage', 'DeferredUpdate'], 'Autocomplete' => ['AutocompleteResult']];
    rule(in_array($answer['type'] ?? '', $may[$kind], true), 'answer '.json_encode($answer['type'] ?? null)." to $kind");
    if ($answer['type'] === 'AutocompleteResult') {
        rule(count($answer['choices']) <= 25, 'too many choices');
        foreach ($answer['choices'] as $choice) {
            text('choice name', $choice['name'], 1, 100);
            text('choice value', $choice['value'], 1, 200);
        }
    }
    if ($answer['type'] === 'Modal') {
        text('modal title', $answer['modal']['title'], 1, 45);
        text('custom_id', $answer['modal']['custom_id'], 1, 100);
        foreach ($answer['modal']['components'] as $field) {
            rule($field['type'] === 'Field' && in_array($field['component']['type'], ['TextInput', 'RadioGroup'], true), 'modal field');
            if ($field['component']['type'] === 'RadioGroup') {
                only($field['component'], ['type', 'custom_id', 'options', 'required'], 'choice');
                rule(count($field['component']['options']) >= 1 && count($field['component']['options']) <= 10, 'a choice needs 1-10 options');
                foreach ($field['component']['options'] as $option) {
                    text('choice label', $option['label'], 1, 100);
                    text('choice value', $option['value'], 1, 100);
                }
            }
            text('field label', $field['label'], 1, 45);
            text('placeholder', $field['component']['placeholder'] ?? 'x', 1, 100);
        }
    }
    in_array($answer['type'], ['Message', 'UpdateMessage'], true) && check_message($answer['data'], $answer['type'] === 'Message');
}

function check_commands(array $commands): void
{
    rule(array_is_list($commands) && count($commands) <= 100, 'commands');
    $names = [];
    foreach ($commands as $command) {
        only($command, ['name', 'description', 'description_localizations', 'options'], 'command');
        rule(preg_match('/^[\p{Ll}\p{Lo}\p{N}_-]{1,32}$/u', $command['name']) === 1 && ! isset($names[$command['name']]), 'command name');
        $names[$command['name']] = true;
        $sum = check_said($command) + mb_strlen($command['name']);
        $optional = false;
        foreach ($command['options'] ?? [] as $option) {
            only($option, ['type', 'name', 'description', 'description_localizations', 'required', 'autocomplete', 'max_length', 'min_length'], 'option');
            rule(in_array($option['type'], ['String', 'Boolean', 'Integer', 'User'], true), 'option type');
            rule(preg_match('/^[\p{Ll}\p{Lo}\p{N}_-]{1,32}$/u', $option['name']) === 1, 'option name');
            rule($option['type'] === 'String' || ! isset($option['autocomplete']), 'autocomplete');
            rule(! ($optional && ($option['required'] ?? false)), 'required options come first');
            $optional = $optional || ! ($option['required'] ?? false);
            $sum += check_said($option) + mb_strlen($option['name']);
        }
        rule($sum <= 8000, "command {$command['name']} is too long: $sum");
    }
}

function check_said(array $one): int
{
    text('description', $one['description'], 1, 100);
    $sum = mb_strlen($one['description']);
    foreach ($one['description_localizations'] ?? [] as $language => $text) {
        rule(preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $language) === 1, "locale $language");
        text("description ($language)", $text, 1, 100);
        $sum += mb_strlen($text);
    }

    return $sum;
}
