<?php
declare(strict_types=1);

use StaticMate\Problem;
use StaticMate\Site;

require dirname(__DIR__) . '/vendor/autoload.php';

function failUsage(string $message = ''): never
{
    if ($message !== '') {
        fwrite(STDERR, $message . PHP_EOL);
    }
    fwrite(STDERR, "Usage: php bin/configure-site.php [--show] [--article-directory PATH] [--template-file FILE|--clear-template] [--add-editable PATH] [--remove-editable PATH] [--images-directory PATH|--clear-images-directory] [--apply]\n");
    exit(2);
}

function safeConfiguration(array $config): array
{
    return ['articleDirectory' => $config['articleDirectory'], 'editableFiles' => $config['editableFiles'],
        'imagesDirectory' => $config['imagesDirectory'] ?? null, 'hasTemplate' => $config['template'] !== null];
}

try {
    $file = getenv('STATICMATE_CONFIG') ?: dirname(__DIR__) . '/config.json';
    $json = is_file($file) ? file_get_contents($file) : false;
    if ($json === false) {
        throw new Problem('Missing private StaticMate configuration.');
    }
    $settings = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($settings) || !is_string($settings['site_root'] ?? null) || !is_string($settings['state_dir'] ?? null)) {
        throw new Problem('Invalid StaticMate configuration.');
    }
    $sameHost = isset($settings['site_url'], $settings['service_url'])
        && rtrim(strtolower((string) $settings['site_url']), '/') === rtrim(strtolower((string) $settings['service_url']), '/');
    $reserved = $sameHost ? ltrim((string) ($settings['service_path_prefix'] ?? ''), '/') : '';
    $site = new Site($settings, $reserved);
    $current = $site->siteConfiguration();
    $proposed = $current;
    $apply = false;
    $show = false;
    $seen = [];
    $arguments = array_slice($argv, 1);
    for ($i = 0; $i < count($arguments); ++$i) {
        $argument = $arguments[$i];
        if ($argument === '--apply') {
            if ($apply) failUsage('Duplicate --apply.');
            $apply = true;
            continue;
        }
        if ($argument === '--show') {
            if ($show) failUsage('Duplicate --show.');
            $show = true;
            continue;
        }
        if (in_array($argument, ['--clear-template', '--clear-images-directory'], true)) {
            $key = $argument === '--clear-template' ? 'template' : 'imagesDirectory';
            if (isset($seen[$key])) failUsage("Contradictory option for $key.");
            $seen[$key] = true;
            $proposed[$key] = null;
            continue;
        }
        if (!in_array($argument, ['--article-directory', '--template-file', '--add-editable', '--remove-editable', '--images-directory'], true)
            || !array_key_exists($i + 1, $arguments)) {
            failUsage("Unknown or incomplete option: $argument");
        }
        $value = $arguments[++$i];
        if ($argument === '--article-directory') {
            if (isset($seen['articleDirectory'])) failUsage('Duplicate --article-directory.');
            $seen['articleDirectory'] = true;
            $proposed['articleDirectory'] = $value;
        } elseif ($argument === '--template-file') {
            if (isset($seen['template'])) failUsage('Contradictory template option.');
            $seen['template'] = true;
            $template = is_file($value) ? file_get_contents($value) : false;
            if ($template === false) throw new Problem('Could not read template file.');
            $proposed['template'] = $template;
        } elseif ($argument === '--images-directory') {
            if (isset($seen['imagesDirectory'])) failUsage('Contradictory images directory option.');
            $seen['imagesDirectory'] = true;
            $proposed['imagesDirectory'] = $value;
        } elseif ($argument === '--add-editable') {
            if (in_array($value, $proposed['editableFiles'], true)) failUsage("Editable path already configured: $value");
            $proposed['editableFiles'][] = $value;
        } else {
            $index = array_search($value, $proposed['editableFiles'], true);
            if ($index === false) failUsage("Editable path is not configured: $value");
            array_splice($proposed['editableFiles'], $index, 1);
        }
    }
    if ($show && ($apply || $seen !== [] || count($arguments) !== 1)) {
        failUsage('--show cannot be combined with changes.');
    }
    if ($show) {
        fwrite(STDOUT, json_encode(safeConfiguration($current), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);
        exit(0);
    }
    if ($seen === [] && $proposed['editableFiles'] === $current['editableFiles']) {
        failUsage('No configuration change supplied.');
    }
    $validated = $site->validateSiteConfiguration($proposed['template'], $proposed['articleDirectory'],
        array_values($proposed['editableFiles']), $proposed['imagesDirectory']);
    $summary = ['current' => safeConfiguration($current), 'proposed' => safeConfiguration($validated)];
    if (!$apply) {
        fwrite(STDOUT, "Dry run; no changes written.\n" . json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);
        exit(0);
    }
    $saved = $site->configureSite($validated['template'], $validated['articleDirectory'],
        $validated['editableFiles'], $validated['imagesDirectory']);
    fwrite(STDOUT, "StaticMate site configuration updated.\n" . json_encode($saved, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);
} catch (JsonException|Problem $error) {
    fwrite(STDERR, 'StaticMate site configuration failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
