<?php
/**
 * Jovion Assistant — Usage Tracking
 *
 * Counts AI requests per day for this install, for display only.
 * Resets at midnight UTC. Nothing is capped here; each provider enforces
 * its own limits.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Jovion_Assistant_Usage {

    const OPTION_KEY = 'jovion_assistant_usage';

    /**
     * Get today's usage count.
     */
    public static function get_today() {
        $data = self::get_data();
        $today = self::today_key();
        return isset($data[$today]) ? (int) $data[$today] : 0;
    }

    /**
     * Increment today's usage count by 1.
     */
    public static function increment() {
        $data = self::get_data();
        $today = self::today_key();
        $data[$today] = (isset($data[$today]) ? (int) $data[$today] : 0) + 1;
        // Garbage-collect: keep only today + yesterday.
        $yesterday = self::date_key(time() - DAY_IN_SECONDS);
        $data = array_intersect_key($data, [$today => 1, $yesterday => 1]);
        update_option(self::OPTION_KEY, $data, false);
    }

    /**
     * Reset usage (admin action).
     */
    public static function reset() {
        delete_option(self::OPTION_KEY);
    }

    private static function get_data() {
        $data = get_option(self::OPTION_KEY, []);
        return is_array($data) ? $data : [];
    }

    private static function today_key() {
        return self::date_key(time());
    }

    private static function date_key($timestamp) {
        return gmdate('Y-m-d', $timestamp); // UTC, matches Gemini's reset
    }
}
