<?php
/**
 * Plugin Name:       Kreosus
 * Plugin URI:        https://kreosus.com/developers
 * Description:       Support buttons, badges and creator cards from Kreosus, Sign in with Kreosus, and posts for your Kreosus supporters.
 * Version:           0.2.2
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Kreosus
 * Author URI:        https://kreosus.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kreosus
 * Domain Path:       /languages
 *
 * @package Kreosus
 */

/*
 * Copyright (C) 2026 Kreosus
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

defined( 'ABSPATH' ) || exit;

define( 'KREOSUS_VERSION', '0.2.2' );
define( 'KREOSUS_FILE', __FILE__ );
define( 'KREOSUS_DIR', plugin_dir_path( __FILE__ ) );

require_once KREOSUS_DIR . 'includes/load.php';

Kreosus_Plugin::boot();
