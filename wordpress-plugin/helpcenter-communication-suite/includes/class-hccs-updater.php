<?php
/**
 * GitHub Releases updater for HelpCenter Communication Suite.
 */
if (!defined('ABSPATH')) { exit; }

final class HCCS_Updater {
    private const REPOSITORY = 'Thegowda0/email-communication-suit';
    private const ASSET_NAME = 'helpcenter-communication-suite.zip';
    private const CACHE_KEY = 'hccs_latest_github_release';
    private const CACHE_TTL = 6 * HOUR_IN_SECONDS;

    public static function init(): void {
        add_filter('pre_set_site_transient_update_plugins', array(__CLASS__, 'inject_update'));
        add_filter('plugins_api', array(__CLASS__, 'plugin_information'), 20, 3);
    }

    private static function plugin_basename(): string {
        return plugin_basename(HCCS_FILE);
    }

    private static function latest_release(bool $force = false): ?array {
        if (!$force) {
            $cached = get_site_transient(self::CACHE_KEY);
            if (is_array($cached) && isset($cached['tag_name'], $cached['asset_url'])) {
                return $cached;
            }
        }

        $response = wp_remote_get(
            'https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest',
            array(
                'timeout' => 12,
                'headers' => array(
                    'Accept' => 'application/vnd.github+json',
                    'X-GitHub-Api-Version' => '2022-11-28',
                    'User-Agent' => 'HelpCenter-Communication-Suite-WordPress-Updater',
                ),
            )
        );

        if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
            return null;
        }

        $release = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($release) || !empty($release['draft']) || !empty($release['prerelease'])) {
            return null;
        }

        $asset_url = '';
        foreach (($release['assets'] ?? array()) as $asset) {
            if (isset($asset['name'], $asset['browser_download_url']) && self::ASSET_NAME === $asset['name']) {
                $asset_url = esc_url_raw($asset['browser_download_url']);
                break;
            }
        }

        if (!$asset_url || empty($release['tag_name'])) {
            return null;
        }

        $data = array(
            'tag_name' => sanitize_text_field($release['tag_name']),
            'version' => ltrim(sanitize_text_field($release['tag_name']), 'v'),
            'asset_url' => $asset_url,
            'html_url' => esc_url_raw($release['html_url'] ?? ''),
            'body' => wp_kses_post($release['body'] ?? ''),
        );
        set_site_transient(self::CACHE_KEY, $data, self::CACHE_TTL);
        return $data;
    }

    public static function inject_update($transient) {
        if (!is_object($transient) || empty($transient->checked)) {
            return $transient;
        }

        $release = self::latest_release();
        if (!$release || !version_compare($release['version'], HCCS_VERSION, '>')) {
            return $transient;
        }

        $plugin = self::plugin_basename();
        $transient->response[$plugin] = (object) array(
            'slug' => dirname($plugin),
            'plugin' => $plugin,
            'new_version' => $release['version'],
            'url' => $release['html_url'],
            'package' => $release['asset_url'],
            'tested' => get_bloginfo('version'),
            'requires' => '6.2',
            'requires_php' => '8.1',
        );
        return $transient;
    }

    public static function plugin_information($result, string $action, $args) {
        if ('plugin_information' !== $action || empty($args->slug) || dirname(self::plugin_basename()) !== $args->slug) {
            return $result;
        }

        $release = self::latest_release();
        if (!$release) {
            return $result;
        }

        return (object) array(
            'name' => 'HelpCenter Communication Suite',
            'slug' => dirname(self::plugin_basename()),
            'version' => $release['version'],
            'author' => '<a href="https://github.com/' . self::REPOSITORY . '">HelpCenter</a>',
            'homepage' => 'https://github.com/' . self::REPOSITORY,
            'download_link' => $release['asset_url'],
            'requires' => '6.2',
            'requires_php' => '8.1',
            'sections' => array(
                'description' => 'Shared email inboxes, assignment, team routing and internal agent communications.',
                'changelog' => $release['body'],
            ),
        );
    }
}
