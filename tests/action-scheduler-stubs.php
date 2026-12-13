<?php
/**
 * Optional Action Scheduler APIs for static analysis.
 * This file is scanned by PHPStan and is never loaded by WordPress.
 *
 * @package WebhookHub
 */
function as_has_scheduled_action( $hook, $args = null, $group = '' ): bool {}
function as_schedule_recurring_action( $timestamp, $interval, $hook, $args = array(), $group = '', $unique = false ): int {}
function as_next_scheduled_action( $hook, $args = null, $group = '' ): int|bool {}
function as_unschedule_all_actions( $hook, $args = array(), $group = '' ): void {}
