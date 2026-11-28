<?php
# Doctis — flat schema definition
#
# Every table is defined once in its current final form using a raw MySQL
# CREATE TABLE IF NOT EXISTS statement. There are no incremental ALTER TABLE
# steps. New tables can be appended as upgrades. A change to an existing table
# is made in its definition here, then applied by a development rebuild:
#
#   bash admin/tools/doctis-drop-and-create-new-database.sh
#
# or, on a database that must keep its data (live), by a schema update script
# in admin/tools/schema-updates/ run through Load Data. That script's ALTERs
# must produce exactly the definition below. See CLAUDE.md, "Database Schema
# Changes".
#
# RULE: never append AddColumnSQL / RenameColumnSQL / AlterColumnSQL steps.
#       Modify the base table definition here.
# Table base names must be descriptive and at most 26 characters, without a
# hard-coded doctis prefix or timestamp. Use db_get_table() for configured
# prefixes/suffixes. Recovery snapshots belong in SQL files, not extra tables.
# See doc/DATABASE_TABLE_NAMING.md.
#
# Each array entry uses the 'UpdateSQL' operation so the installer executes
# the raw SQL directly via ADOdb's ExecuteSQLArray, without any column-type
# translation.
#
# @package    Doctis
# @copyright  Copyright 2025 Inspirati
# @license    GPL-2.0-or-later

/**
 * @uses install_helper_functions_api.php
 */
require_api( 'install_helper_functions_api.php' );

/**
 * Begin schema definition — one entry per table, flat, no incremental steps.
 *
 * IMPORTANT: {config} MUST be step 0 — the installer calls config_set()
 * after each successful step to record database_version, so {config} must
 * exist before step 1 executes.
 */
$g_upgrade = array();
$t_idx = 0;

# ── Step 0: config ──────────────────────────────────────────────────────────
# MUST be first — installer writes database_version into config after each step.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'config' ) . " (
	  `config_id` varchar(64) NOT NULL,
	  `project_id` int(11) NOT NULL DEFAULT 0,
	  `user_id` int(11) NOT NULL DEFAULT 0,
	  `access_reqd` int(11) DEFAULT 0,
	  `type` int(11) DEFAULT 90,
	  `value` longtext NOT NULL,
	  PRIMARY KEY (`config_id`,`project_id`,`user_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 1: ai_sessions ─────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'ai_sessions' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `mode` varchar(16) NOT NULL DEFAULT 'help',
	  `created` int(10) unsigned NOT NULL DEFAULT 1,
	  `updated` int(10) unsigned NOT NULL DEFAULT 1,
	  `history` longtext NOT NULL,
	  `doc_id` varchar(80) DEFAULT NULL,
	  `dwg_id` int(10) unsigned DEFAULT NULL,
	  PRIMARY KEY (`id`),
	  KEY `idx_ai_sessions_user_mode` (`user_id`,`mode`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 2: api_token ───────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'api_token' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `name` varchar(128) NOT NULL,
	  `hash` varchar(128) NOT NULL,
	  `date_created` int(10) unsigned NOT NULL DEFAULT 1,
	  `date_used` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  UNIQUE KEY `idx_user_id_name` (`user_id`,`name`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 3: bug ─────────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'bug' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `reporter_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `handler_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `duplicate_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `priority` smallint(6) NOT NULL DEFAULT 30,
	  `severity` smallint(6) NOT NULL DEFAULT 50,
	  `reproducibility` smallint(6) NOT NULL DEFAULT 10,
	  `status` smallint(6) NOT NULL DEFAULT 10,
	  `resolution` smallint(6) NOT NULL DEFAULT 10,
	  `projection` smallint(6) NOT NULL DEFAULT 10,
	  `eta` smallint(6) NOT NULL DEFAULT 10,
	  `bug_text_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `os` varchar(32) NOT NULL DEFAULT '',
	  `os_build` varchar(32) NOT NULL DEFAULT '',
	  `platform` varchar(32) NOT NULL DEFAULT '',
	  `version` varchar(64) NOT NULL DEFAULT '',
	  `fixed_in_version` varchar(64) NOT NULL DEFAULT '',
	  `build` varchar(32) NOT NULL DEFAULT '',
	  `profile_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `view_state` smallint(6) NOT NULL DEFAULT 10,
	  `summary` varchar(128) NOT NULL DEFAULT '',
	  `sponsorship_total` int(11) NOT NULL DEFAULT 0,
	  `sticky` tinyint(4) NOT NULL DEFAULT 0,
	  `target_version` varchar(64) NOT NULL DEFAULT '',
	  `category_id` int(10) unsigned NOT NULL DEFAULT 1,
	  `date_submitted` int(10) unsigned NOT NULL DEFAULT 1,
	  `due_date` int(10) unsigned NOT NULL DEFAULT 1,
	  `last_updated` int(10) unsigned NOT NULL DEFAULT 1,
	  `document_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `document_sha` varchar(40) NOT NULL DEFAULT '',
	  PRIMARY KEY (`id`),
	  KEY `idx_bug_sponsorship_total` (`sponsorship_total`),
	  KEY `idx_bug_fixed_in_version` (`fixed_in_version`),
	  KEY `idx_bug_status` (`status`),
	  KEY `idx_project` (`project_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 4: bug_file ────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'bug_file' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `bug_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `title` varchar(250) NOT NULL DEFAULT '',
	  `description` varchar(250) NOT NULL DEFAULT '',
	  `diskfile` varchar(250) NOT NULL DEFAULT '',
	  `filename` varchar(250) NOT NULL DEFAULT '',
	  `folder` varchar(250) NOT NULL DEFAULT '',
	  `filesize` int(11) NOT NULL DEFAULT 0,
	  `file_type` varchar(250) NOT NULL DEFAULT '',
	  `content` longblob DEFAULT NULL,
	  `date_added` int(10) unsigned NOT NULL DEFAULT 1,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `bugnote_id` int(10) unsigned DEFAULT 0,
	  PRIMARY KEY (`id`),
	  KEY `idx_bug_file_bug_id` (`bug_id`),
	  KEY `idx_diskfile` (`diskfile`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 5: bug_history ─────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'bug_history' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `bug_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `field_name` varchar(64) NOT NULL,
	  `old_value` varchar(255) NOT NULL,
	  `new_value` varchar(255) NOT NULL,
	  `type` smallint(6) NOT NULL DEFAULT 0,
	  `date_modified` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_bug_history_bug_id` (`bug_id`),
	  KEY `idx_history_user_id` (`user_id`),
	  KEY `idx_bug_history_date_modified` (`date_modified`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 6: bug_monitor ─────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'bug_monitor' ) . " (
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `bug_id` int(10) unsigned NOT NULL DEFAULT 0,
	  PRIMARY KEY (`user_id`,`bug_id`),
	  KEY `idx_bug_id` (`bug_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 7: bug_relationship ────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'bug_relationship' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `source_bug_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `destination_bug_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `relationship_type` smallint(6) NOT NULL DEFAULT 0,
	  PRIMARY KEY (`id`),
	  KEY `idx_relationship_source` (`source_bug_id`),
	  KEY `idx_relationship_destination` (`destination_bug_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 8: bug_revision ────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'bug_revision' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `bug_id` int(10) unsigned NOT NULL,
	  `bugnote_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `user_id` int(10) unsigned NOT NULL,
	  `type` int(10) unsigned NOT NULL,
	  `value` longtext NOT NULL,
	  `timestamp` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_bug_rev_type` (`type`),
	  KEY `idx_bug_rev_id_time` (`bug_id`,`timestamp`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 9: bug_tag ─────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'bug_tag' ) . " (
	  `bug_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `tag_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_attached` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`bug_id`,`tag_id`),
	  KEY `idx_bug_tag_tag_id` (`tag_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 10: bug_text ───────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'bug_text' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `description` longtext NOT NULL,
	  `steps_to_reproduce` longtext NOT NULL,
	  `additional_information` longtext NOT NULL,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 11: bugnote ────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'bugnote' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `bug_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `reporter_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `bugnote_text_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `view_state` smallint(6) NOT NULL DEFAULT 10,
	  `note_type` int(11) DEFAULT 0,
	  `note_attr` varchar(250) DEFAULT '',
	  `time_tracking` int(10) unsigned NOT NULL DEFAULT 0,
	  `last_modified` int(10) unsigned NOT NULL DEFAULT 1,
	  `date_submitted` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_bug` (`bug_id`),
	  KEY `idx_last_mod` (`last_modified`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 12: bugnote_text ───────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'bugnote_text' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `note` longtext NOT NULL,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 13: category ───────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'category' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `name` varchar(128) NOT NULL DEFAULT '',
	  `status` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  UNIQUE KEY `idx_category_project_name` (`project_id`,`name`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 14: custom_field ───────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'custom_field' ) . " (
	  `id` int(11) NOT NULL AUTO_INCREMENT,
	  `name` varchar(64) NOT NULL DEFAULT '',
	  `type` smallint(6) NOT NULL DEFAULT 0,
	  `possible_values` text NOT NULL,
	  `default_value` varchar(255) NOT NULL DEFAULT '',
	  `valid_regexp` varchar(255) NOT NULL DEFAULT '',
	  `access_level_r` smallint(6) NOT NULL DEFAULT 0,
	  `access_level_rw` smallint(6) NOT NULL DEFAULT 0,
	  `length_min` int(11) NOT NULL DEFAULT 0,
	  `length_max` int(11) NOT NULL DEFAULT 0,
	  `require_report` tinyint(4) NOT NULL DEFAULT 0,
	  `require_update` tinyint(4) NOT NULL DEFAULT 0,
	  `display_report` tinyint(4) NOT NULL DEFAULT 0,
	  `display_update` tinyint(4) NOT NULL DEFAULT 1,
	  `require_resolved` tinyint(4) NOT NULL DEFAULT 0,
	  `display_resolved` tinyint(4) NOT NULL DEFAULT 0,
	  `display_closed` tinyint(4) NOT NULL DEFAULT 0,
	  `require_closed` tinyint(4) NOT NULL DEFAULT 0,
	  `filter_by` tinyint(4) NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_custom_field_name` (`name`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 15: custom_field_project ───────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'custom_field_project' ) . " (
	  `field_id` int(11) NOT NULL DEFAULT 0,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `sequence` smallint(6) NOT NULL DEFAULT 0,
	  PRIMARY KEY (`field_id`,`project_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 16: custom_field_string ────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'custom_field_string' ) . " (
	  `field_id` int(11) NOT NULL DEFAULT 0,
	  `bug_id` int(11) NOT NULL DEFAULT 0,
	  `value` varchar(255) NOT NULL DEFAULT '',
	  `text` longtext DEFAULT NULL,
	  PRIMARY KEY (`field_id`,`bug_id`),
	  KEY `idx_custom_field_bug` (`bug_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 17: documents ──────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'documents' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `title` varchar(255) NOT NULL,
	  `author` varchar(255) NOT NULL DEFAULT '',
	  `publisher` varchar(255) NOT NULL DEFAULT '',
	  `reference` varchar(64) NOT NULL DEFAULT '',
	  `number` varchar(64) NOT NULL DEFAULT '',
	  `edition` varchar(64) NOT NULL DEFAULT '',
	  `revision` varchar(64) NOT NULL DEFAULT '',
	  `link_url` varchar(2048) NOT NULL DEFAULT '',
	  `classification` varchar(64) NOT NULL DEFAULT '',
	  `revision_date` int(10) unsigned NOT NULL DEFAULT 1,
	  `release_date` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_documents_reference` (`reference`),
	  KEY `idx_documents_number` (`number`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 18: dwg ────────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
#   kind   — DWG_KIND_DOCUMENT (0): the primary document is a file, the
#            original and only behaviour.  DWG_KIND_SOURCE (1): it is a git
#            tree, so the record is a source repository release or line
#            (doc/git/SOURCE_REPOSITORIES.md).  Set by
#            file_dwg_primary_register() from the object it registers, so it
#            can never disagree with what is stored.
#   frozen — 0: the record follows the repository and offers each new commit
#            as a Draft.  1: it is pinned at its commit and tracks nothing
#            further.  It means the same for both kinds, which is why it is
#            its own column: a frozen source record is a *release* rather
#            than a *line*, and a frozen document is one whose issued
#            version is final, so a later edit in git does not quietly offer
#            itself for approval.
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwg' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `creator_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `owner_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `handler_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `duplicate_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `category_id` int(10) unsigned NOT NULL DEFAULT 1,
	  `document_id` int(10) unsigned NOT NULL DEFAULT 1,
	  `enabled` tinyint(4) NOT NULL DEFAULT 1,
	  `status` smallint(6) NOT NULL DEFAULT 110,
	  `priority` smallint(6) NOT NULL DEFAULT 30,
	  `view_state` smallint(6) NOT NULL DEFAULT 10,
	  `version` varchar(64) NOT NULL DEFAULT '',
	  `discipline` varchar(64) NOT NULL DEFAULT '',
	  `classification` varchar(64) NOT NULL DEFAULT '',
	  `summary` varchar(255) NOT NULL DEFAULT '',
	  `link_url` varchar(2048) NOT NULL DEFAULT '',
	  `date_submitted` int(10) unsigned NOT NULL DEFAULT 1,
	  `last_updated` int(10) unsigned NOT NULL DEFAULT 1,
	  `due_date` int(10) unsigned NOT NULL DEFAULT 1,
	  `dwg_text_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `sticky` tinyint(4) NOT NULL DEFAULT 0,
	  `kind` tinyint(4) NOT NULL DEFAULT 0,
	  `frozen` tinyint(4) NOT NULL DEFAULT 0,
	  PRIMARY KEY (`id`),
	  KEY `idx_dwg_kind` (`project_id`, `kind`),
	  KEY `idx_dwg_status` (`status`),
	  KEY `idx_dwg_project_status` (`project_id`, `status`),
	  KEY `idx_dwg_document_id` (`document_id`),
	  KEY `idx_dwg_last_updated` (`last_updated`),
	  KEY `idx_dwg_date_submitted` (`date_submitted`),
	  KEY `idx_dwg_creator` (`creator_id`),
	  KEY `idx_dwg_owner` (`owner_id`),
	  KEY `idx_dwg_handler` (`handler_id`),
	  KEY `idx_dwg_view_state` (`view_state`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 19: dwg_file ───────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwg_file' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `dwgnote_id` int(10) unsigned DEFAULT 0,
	  `title` varchar(250) NOT NULL DEFAULT '',
	  `description` varchar(250) NOT NULL DEFAULT '',
	  `diskfile` varchar(250) NOT NULL DEFAULT '',
	  `filename` varchar(250) NOT NULL DEFAULT '',
	  `folder` varchar(250) NOT NULL DEFAULT '',
	  `filesize` int(11) NOT NULL DEFAULT 0,
	  `file_type` varchar(250) NOT NULL DEFAULT '',
	  `date_added` int(10) unsigned NOT NULL DEFAULT 1,
	  `content` longblob DEFAULT NULL,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 20: dwg_filters ────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwg_filters' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `user_id` int(11) NOT NULL DEFAULT 0,
	  `project_id` int(11) NOT NULL DEFAULT 0,
	  `is_public` tinyint(4) DEFAULT NULL,
	  `name` varchar(64) NOT NULL DEFAULT '',
	  `filter_string` longtext NOT NULL,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 21: dwg_history ────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwg_history' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `field_name` varchar(64) NOT NULL,
	  `old_value` varchar(255) NOT NULL,
	  `new_value` varchar(255) NOT NULL,
	  `type` smallint(6) NOT NULL DEFAULT 0,
	  `date_modified` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_dwg_history_dwg_id` (`dwg_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 22: dwg_monitor ────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwg_monitor' ) . " (
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  PRIMARY KEY (`user_id`,`dwg_id`),
	  KEY `idx_dwg_id` (`dwg_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 23: dwg_primary_file ───────────────────────────────────────────────
# One canonical primary document file per dwg record.  Primary documents are
# stored exclusively in git (see core/repository_api.php):
#   git_path   — repo-relative path of the file (path-as-data; set at
#                creation from $g_dwg_repo_path_template, or verbatim on
#                repository import).  Unique per repository, enforced by
#                file_dwg_primary_register().
#   git_sha    — the registered/on-record commit SHA.
#   git_branch — branch at time of registration.
# filename is the basename of git_path, kept for display/Content-Disposition.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwg_primary_file' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `filename` varchar(250) NOT NULL DEFAULT '',
	  `filesize` int(11) NOT NULL DEFAULT 0,
	  `file_type` varchar(250) NOT NULL DEFAULT '',
	  `git_sha` varchar(250) NOT NULL DEFAULT '',
	  `git_path` varchar(1024) NOT NULL DEFAULT '',
	  `date_added` int(10) unsigned NOT NULL DEFAULT 1,
	  `description` varchar(255) NOT NULL DEFAULT '',
	  `git_branch` varchar(64) NOT NULL DEFAULT 'main',
	  PRIMARY KEY (`id`),
	  UNIQUE KEY `idx_dwg_primary_file_dwg_id` (`dwg_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 24: repository ─────────────────────────────────────────────────────
# First-class git repository entity (see core/repository_api.php).
# On-disk basename is "<slug>-r<id>"; the immutable "-r<id>" suffix is what
# all lookup resolves by, the slug is cosmetic and follows the owner project
# name.  adopted_from records the source URL/path when the repository was
# imported rather than created empty.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'repository' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `name` varchar(128) NOT NULL,
	  `slug` varchar(128) NOT NULL DEFAULT '',
	  `default_branch` varchar(64) NOT NULL DEFAULT 'main',
	  `owner_project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `adopted_from` varchar(2048) NOT NULL DEFAULT '',
	  `date_created` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_repository_owner_project` (`owner_project_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 25: project_repository ─────────────────────────────────────────────
# Permanent project → repository association, saved on first content use or
# explicit assignment. Several projects may share a store independently of
# their current hierarchy. No row means unassigned (a prospective, unambiguous
# ancestor choice may be displayed). No DDL change is needed for this behaviour.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'project_repository' ) . " (
	  `project_id` int(10) unsigned NOT NULL,
	  `repository_id` int(10) unsigned NOT NULL DEFAULT 0,
	  PRIMARY KEY (`project_id`),
	  KEY `idx_project_repository_repository` (`repository_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 26: dwg_relationship ───────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwg_relationship' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `source_dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `destination_dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `relationship_type` smallint(6) NOT NULL DEFAULT 0,
	  PRIMARY KEY (`id`),
	  KEY `idx_dwg_relationship_source` (`source_dwg_id`),
	  KEY `idx_dwg_relationship_destination` (`destination_dwg_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 27: dwg_revision ───────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwg_revision' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `dwgnote_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `timestamp` int(10) unsigned NOT NULL DEFAULT 1,
	  `type` int(10) unsigned NOT NULL,
	  `value` longtext NOT NULL,
	  PRIMARY KEY (`id`),
	  KEY `idx_dwg_rev_id_time` (`dwg_id`,`timestamp`),
	  KEY `idx_dwg_rev_type` (`type`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 28: dwg_tag ────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwg_tag' ) . " (
	  `dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `tag_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_attached` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`dwg_id`,`tag_id`),
	  KEY `idx_dwg_tag_tag_id` (`tag_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 29: dwg_text ───────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwg_text' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `description` longtext NOT NULL,
	  `steps_to_reproduce` longtext NOT NULL,
	  `additional_information` longtext NOT NULL,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 30: dwgnote ────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwgnote' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `creator_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `dwgnote_text_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `view_state` smallint(6) NOT NULL DEFAULT 10,
	  `date_submitted` int(10) unsigned NOT NULL DEFAULT 1,
	  `last_modified` int(10) unsigned NOT NULL DEFAULT 1,
	  `note_type` int(11) DEFAULT 0,
	  `time_tracking` int(10) unsigned NOT NULL DEFAULT 0,
	  `note_attr` varchar(250) DEFAULT '',
	  PRIMARY KEY (`id`),
	  KEY `idx_dwg` (`dwg_id`),
	  KEY `idx_dwg_last_mod` (`last_modified`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 31: dwgnote_text ───────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwgnote_text' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `note` longtext NOT NULL,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 32: email ──────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'email' ) . " (
	  `email_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `email` varchar(191) NOT NULL DEFAULT '',
	  `subject` varchar(250) NOT NULL DEFAULT '',
	  `metadata` longtext NOT NULL,
	  `body` longtext NOT NULL,
	  `submitted` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`email_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 33: filters ────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'filters' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `user_id` int(11) NOT NULL DEFAULT 0,
	  `project_id` int(11) NOT NULL DEFAULT 0,
	  `is_public` tinyint(4) DEFAULT NULL,
	  `name` varchar(64) NOT NULL DEFAULT '',
	  `filter_string` longtext NOT NULL,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 34: license ────────────────────────────────────────────────────────
# Doctis-specific: a skill, clearance, or qualification held by a user.
# Controls document access. Unrelated to software licensing.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'license' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `enabled` tinyint(4) NOT NULL DEFAULT 1,
	  `name` varchar(128) NOT NULL DEFAULT '',
	  `match_str` varchar(128) NOT NULL DEFAULT '',
	  `type` varchar(128) NOT NULL DEFAULT '',
	  `status` smallint(6) NOT NULL DEFAULT 10,
	  `view_state` smallint(6) NOT NULL DEFAULT 10,
	  `access_min` smallint(6) NOT NULL DEFAULT 10,
	  `description` longtext NOT NULL,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 35: license_dwg_list ───────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'license_dwg_list' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `license_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `status` smallint(6) NOT NULL DEFAULT 10,
	  `date_added` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 36: license_user_list ──────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'license_user_list' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `license_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `status` smallint(6) NOT NULL DEFAULT 10,
	  `date_added` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 37: news ───────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'news' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `poster_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `view_state` smallint(6) NOT NULL DEFAULT 10,
	  `announcement` tinyint(4) NOT NULL DEFAULT 0,
	  `headline` varchar(64) NOT NULL DEFAULT '',
	  `body` longtext NOT NULL,
	  `last_modified` int(10) unsigned NOT NULL DEFAULT 1,
	  `date_posted` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 38: plugin ─────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'plugin' ) . " (
	  `basename` varchar(40) NOT NULL,
	  `enabled` tinyint(4) NOT NULL DEFAULT 0,
	  `protected` tinyint(4) NOT NULL DEFAULT 0,
	  `priority` int(10) unsigned NOT NULL DEFAULT 3,
	  PRIMARY KEY (`basename`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 39: project ────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'project' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `name` varchar(128) NOT NULL DEFAULT '',
	  `status` smallint(6) NOT NULL DEFAULT 10,
	  `enabled` tinyint(4) NOT NULL DEFAULT 1,
	  `view_state` smallint(6) NOT NULL DEFAULT 10,
	  `access_min` smallint(6) NOT NULL DEFAULT 10,
	  `owner_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `file_path` varchar(250) NOT NULL DEFAULT '',
	  `description` longtext NOT NULL,
	  `category_id` int(10) unsigned NOT NULL DEFAULT 1,
	  `inherit_global` tinyint(4) NOT NULL DEFAULT 0,
	  `reference_url1` varchar(255) NOT NULL DEFAULT '',
	  `reference_url2` varchar(255) NOT NULL DEFAULT '',
	  `classification` varchar(255) NOT NULL DEFAULT '',
	  `due_date` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  UNIQUE KEY `idx_project_name` (`name`),
	  KEY `idx_project_view` (`view_state`),
	  KEY `idx_project_owner` (`owner_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 40: project_file ───────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'project_file' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `title` varchar(250) NOT NULL DEFAULT '',
	  `description` varchar(250) NOT NULL DEFAULT '',
	  `diskfile` varchar(250) NOT NULL DEFAULT '',
	  `filename` varchar(250) NOT NULL DEFAULT '',
	  `folder` varchar(250) NOT NULL DEFAULT '',
	  `filesize` int(11) NOT NULL DEFAULT 0,
	  `file_type` varchar(250) NOT NULL DEFAULT '',
	  `content` longblob DEFAULT NULL,
	  `date_added` int(10) unsigned NOT NULL DEFAULT 1,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 41: project_hierarchy ──────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'project_hierarchy' ) . " (
	  `child_id` int(10) unsigned NOT NULL,
	  `parent_id` int(10) unsigned NOT NULL,
	  `inherit_parent` tinyint(4) NOT NULL DEFAULT 0,
	  UNIQUE KEY `idx_project_hierarchy` (`child_id`,`parent_id`),
	  KEY `idx_project_hierarchy_child_id` (`child_id`),
	  KEY `idx_project_hierarchy_parent_id` (`parent_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 42: project_user_list ──────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'project_user_list' ) . " (
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `access_level` smallint(6) NOT NULL DEFAULT 10,
	  PRIMARY KEY (`project_id`,`user_id`),
	  KEY `idx_project_user` (`user_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 43: project_version ────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'project_version' ) . " (
	  `id` int(11) NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `version` varchar(64) NOT NULL DEFAULT '',
	  `description` longtext NOT NULL,
	  `released` tinyint(4) NOT NULL DEFAULT 1,
	  `obsolete` tinyint(4) NOT NULL DEFAULT 0,
	  `date_order` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  UNIQUE KEY `idx_project_version` (`project_id`,`version`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 44: sponsorship ────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'sponsorship' ) . " (
	  `id` int(11) NOT NULL AUTO_INCREMENT,
	  `bug_id` int(11) NOT NULL DEFAULT 0,
	  `user_id` int(11) NOT NULL DEFAULT 0,
	  `amount` int(11) NOT NULL DEFAULT 0,
	  `logo` varchar(128) NOT NULL DEFAULT '',
	  `url` varchar(128) NOT NULL DEFAULT '',
	  `paid` tinyint(4) NOT NULL DEFAULT 0,
	  `date_submitted` int(10) unsigned NOT NULL DEFAULT 1,
	  `last_updated` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_sponsorship_bug_id` (`bug_id`),
	  KEY `idx_sponsorship_user_id` (`user_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 45: tag ────────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'tag' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `name` varchar(100) NOT NULL DEFAULT '',
	  `description` longtext NOT NULL,
	  `date_created` int(10) unsigned NOT NULL DEFAULT 1,
	  `date_updated` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`,`name`),
	  KEY `idx_tag_name` (`name`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 46: tokens ─────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'tokens' ) . " (
	  `id` int(11) NOT NULL AUTO_INCREMENT,
	  `owner` int(11) NOT NULL,
	  `type` int(11) NOT NULL,
	  `value` longtext NOT NULL,
	  `timestamp` int(10) unsigned NOT NULL DEFAULT 1,
	  `expiry` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_typeowner` (`type`,`owner`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 47: user ───────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'user' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `username` varchar(191) NOT NULL DEFAULT '',
	  `realname` varchar(191) NOT NULL DEFAULT '',
	  `email` varchar(191) NOT NULL DEFAULT '',
	  `password` varchar(64) NOT NULL DEFAULT '',
	  `enabled` tinyint(4) NOT NULL DEFAULT 1,
	  `protected` tinyint(4) NOT NULL DEFAULT 0,
	  `access_level` smallint(6) NOT NULL DEFAULT 10,
	  `login_count` int(11) NOT NULL DEFAULT 0,
	  `lost_password_request_count` smallint(6) NOT NULL DEFAULT 0,
	  `failed_login_count` smallint(6) NOT NULL DEFAULT 0,
	  `cookie_string` varchar(64) NOT NULL DEFAULT '',
	  `last_visit` int(10) unsigned NOT NULL DEFAULT 1,
	  `date_created` int(10) unsigned NOT NULL DEFAULT 1,
	  `position_title` varchar(128) NOT NULL DEFAULT '',
	  `company_id` int(10) unsigned NOT NULL DEFAULT 1,
	  `phone` varchar(32) NOT NULL DEFAULT '',
	  `department` varchar(64) NOT NULL DEFAULT '',
	  `reports_to` int(10) unsigned NOT NULL DEFAULT 0,
	  `alternative` varchar(191) NOT NULL DEFAULT '',
	  `meeting_invite` tinyint(4) NOT NULL DEFAULT 2,
	  `email_secondary` varchar(191) NOT NULL DEFAULT '',
	  PRIMARY KEY (`id`),
	  UNIQUE KEY `idx_user_cookie_string` (`cookie_string`),
	  UNIQUE KEY `idx_user_username` (`username`),
	  KEY `idx_enable` (`enabled`),
	  KEY `idx_access` (`access_level`),
	  KEY `idx_email` (`email`),
	  KEY `idx_reports_to` (`reports_to`),
	  KEY `idx_company_id` (`company_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 48: user_pref ──────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'user_pref' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `default_profile` int(10) unsigned NOT NULL DEFAULT 0,
	  `default_project` int(10) unsigned NOT NULL DEFAULT 0,
	  `refresh_delay` int(11) NOT NULL DEFAULT 0,
	  `redirect_delay` int(11) NOT NULL DEFAULT 0,
	  `bugnote_order` varchar(4) NOT NULL DEFAULT 'ASC',
	  `email_on_new` tinyint(4) NOT NULL DEFAULT 0,
	  `email_on_assigned` tinyint(4) NOT NULL DEFAULT 0,
	  `email_on_feedback` tinyint(4) NOT NULL DEFAULT 0,
	  `email_on_resolved` tinyint(4) NOT NULL DEFAULT 0,
	  `email_on_closed` tinyint(4) NOT NULL DEFAULT 0,
	  `email_on_reopened` tinyint(4) NOT NULL DEFAULT 0,
	  `email_on_bugnote` tinyint(4) NOT NULL DEFAULT 0,
	  `email_on_status` tinyint(4) NOT NULL DEFAULT 0,
	  `email_on_priority` tinyint(4) NOT NULL DEFAULT 0,
	  `email_on_priority_min_severity` smallint(6) NOT NULL DEFAULT 10,
	  `email_on_status_min_severity` smallint(6) NOT NULL DEFAULT 10,
	  `email_on_bugnote_min_severity` smallint(6) NOT NULL DEFAULT 10,
	  `email_on_reopened_min_severity` smallint(6) NOT NULL DEFAULT 10,
	  `email_on_closed_min_severity` smallint(6) NOT NULL DEFAULT 10,
	  `email_on_resolved_min_severity` smallint(6) NOT NULL DEFAULT 10,
	  `email_on_feedback_min_severity` smallint(6) NOT NULL DEFAULT 10,
	  `email_on_assigned_min_severity` smallint(6) NOT NULL DEFAULT 10,
	  `email_on_new_min_severity` smallint(6) NOT NULL DEFAULT 10,
	  `email_bugnote_limit` smallint(6) NOT NULL DEFAULT 0,
	  `language` varchar(32) NOT NULL DEFAULT 'english',
	  `timezone` varchar(32) NOT NULL DEFAULT '',
	  `dwgnote_order` varchar(4) NOT NULL DEFAULT 'ASC',
	  `email_dwgnote_limit` smallint(6) NOT NULL DEFAULT 0,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 49: user_print_pref ────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'user_print_pref' ) . " (
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `print_pref` varchar(64) NOT NULL,
	  PRIMARY KEY (`user_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 50: user_profile ───────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'user_profile' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `platform` varchar(32) NOT NULL DEFAULT '',
	  `os` varchar(32) NOT NULL DEFAULT '',
	  `os_build` varchar(32) NOT NULL DEFAULT '',
	  `description` longtext NOT NULL,
	  PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 51: seed — default Global category ─────────────────────────────────
# id=1, project_id=0 = global (available to all projects).
# project.category_id defaults to 1, so this row must exist on a fresh install.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"INSERT INTO " . db_get_table( 'category' ) . "
	 (project_id, user_id, name, status)
	 VALUES (0, 0, 'General', 1)"
);

# ── Step 52: seed — MantisCoreFormatting plugin ─────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"INSERT INTO " . db_get_table( 'plugin' ) . "
	 (basename, enabled)
	 VALUES ('MantisCoreFormatting', 1)"
);

# ── Step 53: seed — default administrator user ──────────────────────────────
# Password is 'root' (MD5).  The cookie_string is randomised at
# install time so it is unique per installation.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"INSERT INTO " . db_get_table( 'user' ) . "
	 (username, realname, email, password,
	  enabled, protected, access_level,
	  login_count, lost_password_request_count, failed_login_count,
	  cookie_string, last_visit, date_created)
	 VALUES ('administrator', '', 'root@localhost', '63a9f0ea7bb98050796b649e85481845',
	         1, 0, 90, 3, 0, 0,
	         '" . md5( mt_rand( 0, mt_getrandmax() ) + mt_rand( 0, mt_getrandmax() ) ) . md5( time() ) . "',
	         UNIX_TIMESTAMP(), UNIX_TIMESTAMP())"
);

# ── Step 54: seed — dwg_text anchor row (id=1) ──────────────────────────────
# The placeholder dwg row (step 56) references dwg_text_id=1.
# longtext columns have no DEFAULT so all three must be specified.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"INSERT INTO " . db_get_table( 'dwg_text' ) . "
	 (description, steps_to_reproduce, additional_information)
	 VALUES ('Empty', 'Empty', 'Empty')"
);

# ── Step 55: seed — documents anchor row (id=1) ─────────────────────────────
# The placeholder dwg row (step 56) has document_id DEFAULT 1.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"INSERT INTO " . db_get_table( 'documents' ) . "
	 (title)
	 VALUES ('Empty')"
);

# ── Step 56: seed — placeholder dwg row (id=1, status=archived) ─────────────
# Issues whose target document has been deleted are reassigned to this dwg.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"INSERT INTO " . db_get_table( 'dwg' ) . "
	 (dwg_text_id, status)
	 VALUES (1, 195)"
);

# ── Steps 57 and 58: permanent no-ops ───────────────────────────────────────
# These were added on the belief that the definition above ended at step 54.
# Steps 24 and 25 had been inserted mid-file, so it already ended at 56. The
# two no-ops pushed the next step to 59, and every database installed since
# records version 59. They must stay: removing them would make the installer
# skip the next two appended steps on those databases.
$g_upgrade[$t_idx++] = null; # 57
$g_upgrade[$t_idx++] = null; # 58

# ── Step 59: staged primary document draft ─────────────────────────────────
# Replacements live here until a manager promotes the draft. The existing
# dwg_primary_file row remains the On Record version, including its old path.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwg_primary_draft' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `filename` varchar(250) NOT NULL DEFAULT '',
	  `filesize` int(11) NOT NULL DEFAULT 0,
	  `file_type` varchar(250) NOT NULL DEFAULT '',
	  `git_sha` varchar(250) NOT NULL DEFAULT '',
	  `git_path` varchar(1024) NOT NULL DEFAULT '',
	  `date_added` int(10) unsigned NOT NULL DEFAULT 1,
	  `description` varchar(255) NOT NULL DEFAULT '',
	  `git_branch` varchar(64) NOT NULL DEFAULT 'main',
	  PRIMARY KEY (`id`),
	  UNIQUE KEY `idx_dwg_primary_draft_dwg_id` (`dwg_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 60: meeting ────────────────────────────────────────────────────────
# One row per meeting planned through the Meeting Assistant. The agenda and
# minutes are revisions of one Doctis document (dwg_id) when a meeting project
# is configured; otherwise dwg_id stays 0 and only this record exists.
# status: 10 agenda issued, 20 minutes drafted, 30 minutes approved, 90 cancelled.
# series_id: id of the first meeting of a series (0 = not in a series).
# sequence: calendar invitation revision (iCalendar SEQUENCE), bumped on
# reschedule and cancellation.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'meeting' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `series_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `sequence` smallint(5) unsigned NOT NULL DEFAULT 0,
	  `doc_ref` varchar(80) NOT NULL DEFAULT '',
	  `title` varchar(255) NOT NULL DEFAULT '',
	  `department` varchar(16) NOT NULL DEFAULT '',
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `git_path` varchar(1024) NOT NULL DEFAULT '',
	  `chair_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `minute_taker_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_start` int(10) unsigned NOT NULL DEFAULT 1,
	  `timezone` varchar(64) NOT NULL DEFAULT '',
	  `duration` smallint(5) unsigned NOT NULL DEFAULT 60,
	  `location` varchar(128) NOT NULL DEFAULT '',
	  `status` smallint(6) NOT NULL DEFAULT 10,
	  `created_by` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_created` int(10) unsigned NOT NULL DEFAULT 1,
	  `date_updated` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  UNIQUE KEY `idx_meeting_doc_ref` (`doc_ref`),
	  KEY `idx_meeting_date_start` (`date_start`),
	  KEY `idx_meeting_series` (`series_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 61: meeting_invitee ────────────────────────────────────────────────
# user_id 0 = named attendee with no Doctis account.
# attendance: 0 invited, 10 attended, 20 apologies.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'meeting_invitee' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `meeting_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `name` varchar(128) NOT NULL DEFAULT '',
	  `attendance` smallint(6) NOT NULL DEFAULT 0,
	  PRIMARY KEY (`id`),
	  KEY `idx_meeting_invitee_meeting` (`meeting_id`),
	  KEY `idx_meeting_invitee_user` (`user_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 62: meeting_action ─────────────────────────────────────────────────
# Actions captured in a meeting's minutes. When the chair approves the
# minutes, each becomes a Doctis issue (bug_id) in the meeting project.
# owner_id 0 = owner without a Doctis account (owner_name only).
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'meeting_action' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `meeting_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `ref` varchar(16) NOT NULL DEFAULT '',
	  `description` varchar(1024) NOT NULL DEFAULT '',
	  `owner_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `owner_name` varchar(128) NOT NULL DEFAULT '',
	  `due_date` int(10) unsigned NOT NULL DEFAULT 0,
	  `bug_id` int(10) unsigned NOT NULL DEFAULT 0,
	  PRIMARY KEY (`id`),
	  KEY `idx_meeting_action_meeting` (`meeting_id`),
	  KEY `idx_meeting_action_bug` (`bug_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 63: meeting_series ─────────────────────────────────────────────────
# Recurrence of a meeting series, keyed by the series root (the first
# meeting's id). scripts/meeting_schedule.php creates each next occurrence.
# recurrence: weekly, fortnightly, monthly (same weekday of the month).
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'meeting_series' ) . " (
	  `series_id` int(10) unsigned NOT NULL,
	  `recurrence` varchar(16) NOT NULL DEFAULT '',
	  `timezone` varchar(64) NOT NULL DEFAULT '',
	  `active` tinyint(4) NOT NULL DEFAULT 1,
	  `updated_by` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_updated` int(10) unsigned NOT NULL DEFAULT 1,
	  `last_run` int(10) unsigned NOT NULL DEFAULT 0,
	  `last_error` varchar(255) NOT NULL DEFAULT '',
	  PRIMARY KEY (`series_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 64: ai_knowledge ───────────────────────────────────────────────────
# Knowledge base shared by the AI Assistant's Help and Meeting modes, built
# from what users teach it. status: 10 unverified (visible to all, labelled),
# 30 published (reviewed by a manager), 90 retired. project_id 0 = everyone;
# otherwise only users with access to that project. supersedes: the entry
# this one corrects (0 = none).
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'ai_knowledge' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `question` varchar(255) NOT NULL DEFAULT '',
	  `answer` text NOT NULL,
	  `keywords` varchar(255) NOT NULL DEFAULT '',
	  `page` varchar(255) NOT NULL DEFAULT '',
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `status` smallint(6) NOT NULL DEFAULT 10,
	  `source` varchar(16) NOT NULL DEFAULT '',
	  `supersedes` int(10) unsigned NOT NULL DEFAULT 0,
	  `created_by` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_created` int(10) unsigned NOT NULL DEFAULT 1,
	  `updated_by` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_updated` int(10) unsigned NOT NULL DEFAULT 1,
	  `reviewed_by` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_reviewed` int(10) unsigned NOT NULL DEFAULT 0,
	  PRIMARY KEY (`id`),
	  KEY `idx_ai_knowledge_status` (`status`),
	  FULLTEXT KEY `idx_ai_knowledge_text` (`question`,`keywords`,`answer`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 65: topic_catalogue ────────────────────────────────────────────────
# Document Topics (doc/topics/TOPICS_PLAN.md). A versioned list of Topics,
# e.g. STD-ENG-004 Rev A. source_dwg_id is the registered standard it comes
# from (0 = none). status: 10 Draft (editable), 30 Published (frozen; Topics
# can only be retired), 90 Retired (no new adoption).
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'topic_catalogue' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `name` varchar(128) NOT NULL DEFAULT '',
	  `revision` varchar(32) NOT NULL DEFAULT '',
	  `source_dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `status` smallint(6) NOT NULL DEFAULT 10,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_created` int(10) unsigned NOT NULL DEFAULT 1,
	  `date_updated` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  UNIQUE KEY `idx_topic_catalogue_name_revision` (`name`, `revision`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 66: topic ──────────────────────────────────────────────────────────
# One Topic of a catalogue. code is a string so "00" keeps its leading zero.
# parent_id 0 = principal Topic; otherwise a principal Topic of the same
# catalogue (one level only). The grouping is for display: a child never
# affects its parent's state. enabled 0 = retired.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'topic' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `catalogue_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `code` varchar(8) NOT NULL DEFAULT '',
	  `parent_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `title` varchar(128) NOT NULL DEFAULT '',
	  `description` text NOT NULL,
	  `sort_order` int(11) NOT NULL DEFAULT 0,
	  `enabled` tinyint(4) NOT NULL DEFAULT 1,
	  `date_created` int(10) unsigned NOT NULL DEFAULT 1,
	  `date_updated` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  UNIQUE KEY `idx_topic_catalogue_code` (`catalogue_id`, `code`),
	  KEY `idx_topic_parent` (`parent_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 67: topic_project ──────────────────────────────────────────────────
# Topics enablement for a project and the catalogue it adopted. Disabling
# keeps every Topic record of the project.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'topic_project' ) . " (
	  `project_id` int(10) unsigned NOT NULL,
	  `catalogue_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `enabled` tinyint(4) NOT NULL DEFAULT 1,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_updated` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`project_id`),
	  KEY `idx_topic_project_catalogue` (`catalogue_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 68: topic_applicability ────────────────────────────────────────────
# Applicability decisions, append-only: the newest row per (project, topic)
# is current and older rows are its history. No row = Undecided.
# applicability: 0 Undecided, 10 Applicable, 20 Not applicable.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'topic_applicability' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `topic_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `applicability` smallint(6) NOT NULL DEFAULT 0,
	  `rationale` varchar(1024) NOT NULL DEFAULT '',
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_decided` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_topic_applicability_project_topic` (`project_id`, `topic_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 69: dwg_topic ──────────────────────────────────────────────────────
# A document tagged with a Topic in a project's Topic profile. project_id is
# the profile's project (equal to dwg.project_id for now). extent: 10 the
# document is part of the Topic's documentation, 20 it is the whole of it.
# locator: which sections of the document are relevant. Changes are logged
# in {dwg_history}.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'dwg_topic' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `topic_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `extent` smallint(6) NOT NULL DEFAULT 10,
	  `locator` varchar(255) NOT NULL DEFAULT '',
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_added` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  UNIQUE KEY `idx_dwg_topic_project_dwg_topic` (`project_id`, `dwg_id`, `topic_id`),
	  KEY `idx_dwg_topic_dwg` (`dwg_id`),
	  KEY `idx_dwg_topic_topic` (`topic_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 70: topic_milestone ────────────────────────────────────────────────
# Documentation Topics phase 2: a project's ordered lifecycle milestones
# (default list from STD-ENG-004 §6). Expectations fall due from a milestone;
# states follow milestone order, not dates. date_achieved 0 = not achieved.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'topic_milestone' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `name` varchar(64) NOT NULL DEFAULT '',
	  `description` varchar(255) NOT NULL DEFAULT '',
	  `sort_order` int(11) NOT NULL DEFAULT 0,
	  `date_achieved` int(10) unsigned NOT NULL DEFAULT 0,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_updated` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_topic_milestone_project` (`project_id`, `sort_order`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 71: topic_expectation ──────────────────────────────────────────────
# Information a project requires for a Topic: due from milestone_id, at the
# required maturity (10 Draft, 20 Under Review, 30 Approved). revision is
# incremented by every change; assessments record the revision they judged.
# enabled 0 = retired.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'topic_expectation' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `topic_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `statement` varchar(1024) NOT NULL DEFAULT '',
	  `owner_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `milestone_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `maturity` smallint(6) NOT NULL DEFAULT 10,
	  `revision` int(10) unsigned NOT NULL DEFAULT 1,
	  `enabled` tinyint(4) NOT NULL DEFAULT 1,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_created` int(10) unsigned NOT NULL DEFAULT 1,
	  `date_updated` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_topic_expectation_project_topic` (`project_id`, `topic_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 72: topic_expectation_revision ─────────────────────────────────────
# Append-only copy of every expectation revision (audit trail).
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'topic_expectation_revision' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `expectation_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `revision` int(10) unsigned NOT NULL DEFAULT 1,
	  `statement` varchar(1024) NOT NULL DEFAULT '',
	  `owner_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `milestone_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `maturity` smallint(6) NOT NULL DEFAULT 10,
	  `enabled` tinyint(4) NOT NULL DEFAULT 1,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_changed` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_topic_expectation_revision_expectation` (`expectation_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 73: topic_evidence ─────────────────────────────────────────────────
# A document (tagged with the expectation's Topic) offered as evidence for an
# expectation, with the relevant sections. Changes are logged in
# {dwg_history}.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'topic_evidence' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `expectation_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `locator` varchar(255) NOT NULL DEFAULT '',
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_added` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  UNIQUE KEY `idx_topic_evidence_expectation_dwg` (`expectation_id`, `dwg_id`),
	  KEY `idx_topic_evidence_dwg` (`dwg_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 74: topic_assessment ───────────────────────────────────────────────
# Append-only adequacy assessments. finding: 10 Adequate, 20 Gap. evidence is
# JSON: the evidence set judged, each item {dwg_id, version, status, locator}
# where version is the On Record commit ("sha:…") or, without a primary
# file, the document's edition/revision ("rev:…"). A later change to any of
# these, or to the expectation revision, makes the assessment stale.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'topic_assessment' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `expectation_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `expectation_revision` int(10) unsigned NOT NULL DEFAULT 1,
	  `milestone_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `finding` smallint(6) NOT NULL DEFAULT 10,
	  `rationale` text NOT NULL,
	  `evidence` text NOT NULL,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_assessed` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_topic_assessment_expectation` (`expectation_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 75: topic_profile ──────────────────────────────────────────────────
# Authorisations of a project's Topic profile (applicability, expectations,
# milestones). Each authorisation is a new revision; the newest row is
# current. fingerprint: hash of the profile content authorised, so a later
# change is detected by content rather than by time.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'topic_profile' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `revision` int(10) unsigned NOT NULL DEFAULT 1,
	  `note` varchar(255) NOT NULL DEFAULT '',
	  `fingerprint` varchar(64) NOT NULL DEFAULT '',
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_authorised` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_topic_profile_project` (`project_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 76: topic_snapshot ─────────────────────────────────────────────────
# Documentation Topics phase 3: frozen record of a project's Topic coverage
# at a milestone, for a technical review or baseline decision. data is JSON
# captured in one consistent read (applicability, tags, expectations, states,
# evidence versions, assessments, profile revision); data_hash is its
# SHA-256. Rows are never updated. Rendering re-applies current permissions.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'topic_snapshot' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `title` varchar(128) NOT NULL DEFAULT '',
	  `milestone_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `milestone_name` varchar(64) NOT NULL DEFAULT '',
	  `readiness` varchar(32) NOT NULL DEFAULT '',
	  `profile_revision` int(10) unsigned NOT NULL DEFAULT 0,
	  `catalogue_label` varchar(170) NOT NULL DEFAULT '',
	  `data` longtext NOT NULL,
	  `data_hash` varchar(64) NOT NULL DEFAULT '',
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_created` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_topic_snapshot_project` (`project_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 77: topic_event ────────────────────────────────────────────────────
# Project-level activity log of Documentation Topics actions (enablement,
# decisions, milestones, expectations, evidence, assessments, profile
# authorisations, snapshots, catalogue migration, shared documents).
# Append-only. Document-level tag changes are also in {dwg_history}.
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'topic_event' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `project_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `action` varchar(32) NOT NULL DEFAULT '',
	  `detail` varchar(1024) NOT NULL DEFAULT '',
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `date_event` int(10) unsigned NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  KEY `idx_topic_event_project` (`project_id`, `id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 78: retained AI conversations (legacy ai_sessions remains intact) ────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'ai_conversation' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `mode` varchar(16) NOT NULL DEFAULT '',
	  `context_key` varchar(80) NOT NULL DEFAULT '',
	  `created` int(10) unsigned NOT NULL DEFAULT 1,
	  `updated` int(10) unsigned NOT NULL DEFAULT 1,
	  `archived` int(10) unsigned NOT NULL DEFAULT 0,
	  `history` longtext NOT NULL,
	  `doc_id` varchar(80) NOT NULL DEFAULT '',
	  `dwg_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `busy_until` int(10) unsigned NOT NULL DEFAULT 0,
	  `pending_request_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `revision` int(10) unsigned NOT NULL DEFAULT 0,
	  PRIMARY KEY (`id`),
	  KEY `idx_ai_conversation_user_mode` (`user_id`, `mode`, `id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

# ── Step 79: AI request evidence, recorded before the external call ────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'ai_request' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `conversation_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
	  `started` int(10) unsigned NOT NULL DEFAULT 1,
	  `finished` int(10) unsigned NOT NULL DEFAULT 0,
	  `status` varchar(16) NOT NULL DEFAULT 'pending',
	  `request_data` longtext NOT NULL,
	  `response_data` longtext NOT NULL,
	  PRIMARY KEY (`id`),
	  KEY `idx_ai_request_conversation` (`conversation_id`, `id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

# ── Step 80: preserve every legacy transcript, including users not yet returned ─
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"INSERT INTO " . db_get_table( 'ai_conversation' ) . " (user_id, mode, context_key, created, updated, history, doc_id, dwg_id)
	 SELECT s.user_id, s.mode, COALESCE(s.doc_id, ''), s.created, s.updated, s.history,
	        COALESCE(s.doc_id, ''), COALESCE(s.dwg_id, 0)
	 FROM " . db_get_table( 'ai_sessions' ) . " s
	 WHERE NOT EXISTS (SELECT 1 FROM " . db_get_table( 'ai_conversation' ) . " c WHERE c.user_id=s.user_id AND c.mode=s.mode)"
);

# ── Step 81: company ─────────────────────────────────────────────────────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"CREATE TABLE IF NOT EXISTS " . db_get_table( 'company' ) . " (
	  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
	  `name` varchar(128) NOT NULL DEFAULT '',
	  `enabled` tinyint(4) NOT NULL DEFAULT 1,
	  PRIMARY KEY (`id`),
	  UNIQUE KEY `idx_company_name` (`name`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci"
);

# ── Step 82: reserved default company for all new and migrated users ───────────
$g_upgrade[$t_idx++] = array( 'UpdateSQL',
	"INSERT INTO " . db_get_table( 'company' ) . " (id, name, enabled) VALUES (1, 'Not specified', 1)"
);

# ── End of schema definition ─────────────────────────────────────────────────
# $t_idx = 83 → database_version = 82 on a fresh install.
#
# To add a new table: append a new step here and run the schema upgrade.
# Label it "Step N" with its real index, which is the database_version the
#   installer records after running it.
# Do NOT insert steps between existing entries — always append. An inserted
#   step is never run by databases already past it, and shifts the version
#   numbers of everything after it.
# Never remove or renumber a step: replace an obsolete one with null.
# Do NOT add incremental ALTER TABLE steps — modify the base CREATE TABLE.

unset( $t_idx );
