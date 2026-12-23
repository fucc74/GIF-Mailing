<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GIFM_Schema {

	const VERSION = '4';

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'gifm_' . $name;
	}

	public static function maybe_upgrade(): void {
		if ( get_option( 'gifm_db_version' ) !== self::VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$end = 'ENGINE=InnoDB ' . $wpdb->get_charset_collate();

		$tables = array(
			'subscribers'  => "id bigint unsigned NOT NULL AUTO_INCREMENT,
				email varchar(190) NOT NULL,
				first_name varchar(100) NOT NULL DEFAULT '',
				last_name varchar(100) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'unconfirmed',
				token char(32) NOT NULL,
				consent_at datetime DEFAULT NULL,
				consent_source varchar(190) NOT NULL DEFAULT '',
				consent_ip varchar(45) NOT NULL DEFAULT '',
				consent_text text,
				confirm_token char(32) DEFAULT NULL,
				confirm_expires_at datetime DEFAULT NULL,
				tracking tinyint NOT NULL DEFAULT 0,
				orders_count int unsigned NOT NULL DEFAULT 0,
				last_order_at datetime DEFAULT NULL,
				orders_checked_at datetime DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY email (email),
				UNIQUE KEY token (token),
				KEY status (status),
				KEY confirm_token (confirm_token)",
			'lists'        => "id bigint unsigned NOT NULL AUTO_INCREMENT,
				name varchar(190) NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY name (name)",
			'memberships'  => "list_id bigint unsigned NOT NULL,
				subscriber_id bigint unsigned NOT NULL,
				PRIMARY KEY  (list_id,subscriber_id),
				KEY subscriber_id (subscriber_id)",
			'campaigns'    => "id bigint unsigned NOT NULL AUTO_INCREMENT,
				list_id bigint unsigned NOT NULL,
				subject varchar(255) NOT NULL,
				html mediumtext NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'draft',
				template varchar(20) NOT NULL DEFAULT '',
				posts_count tinyint unsigned NOT NULL DEFAULT 0,
				final_html mediumtext,
				scheduled_at datetime DEFAULT NULL,
				auto_key varchar(100) DEFAULT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY auto_key (auto_key)",
			'queue'        => "id bigint unsigned NOT NULL AUTO_INCREMENT,
				campaign_id bigint unsigned NOT NULL,
				subscriber_id bigint unsigned NOT NULL,
				email varchar(190) NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'pending',
				attempts tinyint unsigned NOT NULL DEFAULT 0,
				next_attempt_at datetime NOT NULL,
				claimed_at datetime DEFAULT NULL,
				sent_at datetime DEFAULT NULL,
				message_id varchar(190) NOT NULL DEFAULT '',
				error varchar(255) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				vars text,
				track char(32) DEFAULT NULL,
				opened_at datetime DEFAULT NULL,
				clicked_at datetime DEFAULT NULL,
				bounced_at datetime DEFAULT NULL,
				UNIQUE KEY campaign_email (campaign_id,email),
				KEY email (email),
				KEY track (track),
				KEY message_id (message_id),
				KEY due (status,next_attempt_at)",
			'events'       => "id bigint unsigned NOT NULL AUTO_INCREMENT,
				email varchar(190) NOT NULL,
				campaign_id bigint unsigned DEFAULT NULL,
				type varchar(30) NOT NULL,
				detail varchar(255) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY email (email)",
			'runs'         => "id bigint unsigned NOT NULL AUTO_INCREMENT,
				automation varchar(30) NOT NULL,
				occurrence varchar(60) NOT NULL DEFAULT '',
				subscriber_id bigint unsigned NOT NULL,
				email varchar(190) NOT NULL,
				step_id varchar(16) NOT NULL DEFAULT '',
				status varchar(10) NOT NULL DEFAULT 'active',
				next_at datetime NOT NULL,
				started_at datetime NOT NULL,
				vars text,
				PRIMARY KEY  (id),
				UNIQUE KEY once (automation,occurrence,email),
				KEY due (status,next_at)",
			'links'        => "id bigint unsigned NOT NULL AUTO_INCREMENT,
				campaign_id bigint unsigned NOT NULL,
				url_hash char(32) NOT NULL,
				url text NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY campaign_url (campaign_id,url_hash)",
			'carts'        => "email varchar(190) NOT NULL,
				items text NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (email)",
			'nonces'       => "nonce char(32) NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (nonce)",
			'suppressions' => "email varchar(190) NOT NULL,
				reason varchar(20) NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (email)",
		);

		foreach ( $tables as $name => $columns ) {
			dbDelta( 'CREATE TABLE ' . self::table( $name ) . " (\n$columns\n) $end;" );
		}
		update_option( 'gifm_db_version', self::VERSION, false );
	}
}
