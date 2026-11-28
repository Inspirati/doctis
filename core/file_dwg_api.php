<?php
# MantisBT - A PHP based bugtracking system

# MantisBT is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 2 of the License, or
# (at your option) any later version.
#
# MantisBT is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with MantisBT.  If not, see <http://www.gnu.org/licenses/>.

/**
 * File API
 *
 * @package CoreAPI
 * @subpackage FileAPI
 * @copyright Copyright 2000 - 2002  Kenzaburo Ito - kenito@300baud.org
 * @copyright Copyright 2002  MantisBT Team - mantisbt-dev@lists.sourceforge.net
 * @link http://www.mantisbt.org
 *
 * @uses access_api.php
 * @uses antispam_api.php
 * @uses authentication_api.php
 * @uses bug_api.php
 * @uses config_api.php
 * @uses constant_inc.php
 * @uses database_api.php
 * @uses gpc_api.php
 * @uses helper_api.php
 * @uses history_api.php
 * @uses project_api.php
 * @uses utility_api.php
 *
 * @noinspection PhpComposerExtensionStubsInspection FileInfo is optional
 */

require_api( 'access_dwg_api.php' );
require_api( 'antispam_api.php' );
require_api( 'authentication_api.php' );
require_api( 'dwg_api.php' );
require_api( 'category_api.php' );
require_api( 'config_api.php' );
require_api( 'constant_inc.php' );
require_api( 'database_api.php' );
require_api( 'git_lfs_api.php' );
require_api( 'gpc_api.php' );
require_api( 'helper_api.php' );
require_api( 'history_dwg_api.php' );
require_api( 'project_api.php' );
require_api( 'repository_api.php' );
require_api( 'utility_api.php' );

use Mantis\Exceptions\ClientException;
use Mantis\Exceptions\ServiceException;

$g_cache_file_count = array();

/**
 * Attached specified files to issue.
 *
 * @param int   $p_bug_id     The bug id.
 * @param array $p_files      The array of files, if null, then do nothing.
 * @param int   $p_bugnote_id The bugnote id, or 0 if issue attachments.
 *
 * @return array Array of file info arrays.
 * @throws ClientException
 * @throws ServiceException
 */
function file_dwg_attach_files( $p_bug_id, $p_files, $p_bugnote_id = 0 ) {
	if( $p_files === null || count( $p_files ) == 0 ) {
		return array();
	}

	$t_file_infos = array();
	foreach( $p_files as $t_file ) {
		if( !empty( $t_file['name'] ) ) {
			# $p_bug_id, array $p_file, $p_table = 'dwg', $p_title = '', $p_desc = '', $p_user_id = null, $p_date_added = 0, $p_skip_bug_update = false, $p_bugnote_id = 0
			$t_file_infos[] = file_dwg_add(
				$p_bug_id,
				$t_file,
				'dwg',
				'', /* title */
				'', /* desc */
				null, /* user_id */
				0, /* date_added */
				0, /* skip_bug_update */
				$p_bugnote_id );
		}
	}

	return $t_file_infos;
}

/**
 * Gets the filename without the bug id prefix.
 *
 * @param string $p_filename Filename.
 *
 * @return string
 */
function file_dwg_get_display_name( $p_filename ) {
	# Check if it's a project document filename (doc-0000000-filename)
	# or a bug attachment filename (0000000-filename)
	# for newer filenames, the filename in schema is correct.
	# This is important to handle filenames with '-'s properly
	$t_doc_match = '/^' . config_get( 'document_files_prefix' ) . '-\d{7}-/';
	$t_name = preg_split( $t_doc_match, $p_filename );
	if( isset( $t_name[1] ) ) {
		return $t_name[1];
	} else {
		$t_bug_match = '/^\d{7}-/';
		$t_name = preg_split( $t_bug_match, $p_filename );
		return $t_name[1] ?? $p_filename;
	}
}

/**
 * Fills the cache with the attachment count from a list of bugs.
 *
 * If the bug doesn't have attachments, cache its value as 0.
 *
 * @global array $g_cache_file_count
 * @param array $p_bug_ids Array of bug ids
 *
 * @return void
 */
function file_dwg_attachment_count_cache( array $p_bug_ids ) {
	global $g_cache_file_count;

	if( empty( $p_bug_ids ) ) {
		return;
	}

	$t_ids_to_search = array();
	foreach( $p_bug_ids as $t_id ) {
		$c_id = (int)$t_id;
		$t_ids_to_search[$c_id] = $c_id;
	}

	db_param_push();
	$t_params = array();
	$t_in_values = array();
	foreach( $t_ids_to_search as $t_id ) {
		$t_params[] = (int)$t_id;
		$t_in_values[] = db_param();
	}

	$t_query = 'SELECT B.id AS dwg_id, COUNT(F.dwg_id) AS attachments'
			. ' FROM {dwg} B JOIN {dwg_file} F ON ( B.id = F.dwg_id )'
			. ' WHERE B.id IN (' . implode( ',', $t_in_values ) . ')'
			. ' GROUP BY B.id';

	$t_result = db_query( $t_query, $t_params );
	while( $t_row = db_fetch_array( $t_result ) ) {
		$c_bug_id = (int)$t_row['dwg_id'];
		$g_cache_file_count[$c_bug_id] = (int)$t_row['attachments'];
		unset( $t_ids_to_search[$c_bug_id] );
	}

	# set bugs without result to 0
	foreach( $t_ids_to_search as $t_id ) {
		$g_cache_file_count[$t_id] = 0;
	}
}

/**
 * Check the number of attachments a bug has (if any).
 *
 * @param int $p_bug_id A bug identifier.
 *
 * @return int
 */
function file_dwg_attachment_count( $p_bug_id ) {
	global $g_cache_file_count;

	# If it's not in cache, load the value
	if( !isset( $g_cache_file_count[$p_bug_id] ) ) {
		file_dwg_attachment_count_cache( array( (int)$p_bug_id ) );
	}

	return $g_cache_file_count[$p_bug_id];
}

/**
 * Clear a bug from the cache or all bugs if no bug id specified.
 *
 * @param int $p_bug_id A bug identifier to clear (optional).
 *
 * @return bool
 * @access public
 */
function file_dwg_attachment_count_clear_cache( $p_bug_id = null ) {
	global $g_cache_file_count;

	if( null === $p_bug_id ) {
		$g_cache_file_count = array();
	} else {
		unset( $g_cache_file_count[(int)$p_bug_id] );
	}

	return true;
}

/**
 * Check if a specific bug has attachments.
 *
 * @param int $p_bug_id A bug identifier.
 *
 * @return bool
 */
function file_dwg_has_attachments( $p_bug_id ) {
	if( file_dwg_attachment_count( $p_bug_id ) > 0 ) {
		return true;
	} else {
		return false;
	}
}

/**
 * Check if the current user can view or download attachments.
 *
 * Generic call used by
 * - {@see file_dwg_can_view_dwg_attachments()}
 * - {@see file_dwg_can_view_dwgnote_attachments}
 * - {@see file_dwg_can_download_dwg_attachments()}
 * - {@see file_dwg_can_download_dwgnote_attachments}
 *
 * @param string   $p_action           'view' or 'download'
 * @param int      $p_bug_id           A bug identifier
 * @param int      $p_uploader_user_id The user who uploaded the attachment
 * @param int|null $p_bugnote_id       If specified, will check at bugnote level
 *
 * @return bool
 * @throws ClientException
 *
 * @internal Should not be used outside of File API.
 */
function file_dwg_can_view_or_download( $p_action, $p_bug_id, $p_uploader_user_id, $p_bugnote_id = null ) {
	switch( $p_action ) {
		case 'view':
			$t_threshold_global = 'view_attachments_threshold';
			$t_threshold_own = 'allow_view_own_attachments';
			break;
		case 'download':
			$t_threshold_global = 'download_attachments_threshold';
			$t_threshold_own = 'allow_download_own_attachments';
			break;
		default:
			trigger_error( ERROR_GENERIC, ERROR );
			return false;
	}

	$t_project_id = dwg_get_field( $p_bug_id, 'project_id' );
	$t_access_global = config_get( $t_threshold_global,null, null, $t_project_id );

	if( $p_bugnote_id === null ) {
		$t_can_access = access_has_dwg_level( $t_access_global, $p_bug_id );
	} else {
		$t_can_access = access_has_dwgnote_level( $t_access_global, $p_bugnote_id );
	}
	if( $t_can_access ) {
		return true;
	}

	$t_uploaded_by_me = auth_get_current_user_id() == $p_uploader_user_id;
	$t_view_own = config_get( $t_threshold_own, null, null, $t_project_id );
	return $t_uploaded_by_me && $t_view_own;
}

/**
 * Check if the current user can view attachments for the specified bug.
 *
 * @param int $p_bug_id           A bug identifier.
 * @param int $p_uploader_user_id A user identifier.
 *
 * @return bool
 * @throws ClientException
 */
function file_dwg_can_view_dwg_attachments( $p_bug_id, $p_uploader_user_id = null ) {
	return file_dwg_can_view_or_download( 'view', $p_bug_id, $p_uploader_user_id );
}

/**
 * Check if the current user can view attachments for the specified bug note.
 *
 * @param int $p_bugnote_id       A bugnote identifier.
 * @param int $p_uploader_user_id The user who uploaded the attachment.
 * @param int $p_bug_id           The bug id, if null, will be retrieved
 *                                from bugnote record.
 *
 * @return bool
 * @throws ClientException
 */
function file_dwg_can_view_dwgnote_attachments( $p_bugnote_id, $p_uploader_user_id = null, $p_bug_id = null ) {
	if( $p_bugnote_id == 0 ) {
		return true;
	}

	if( $p_bug_id === null ) {
		$t_bug_id = dwgnote_get_field( $p_bugnote_id, 'dwg_id' );
	} else {
		$t_bug_id = (int)$p_bug_id;
	}

	return file_dwg_can_view_or_download( 'view', $t_bug_id, $p_uploader_user_id );
}

/**
 * Check if the current user can download attachments for the specified bug.
 *
 * @param int $p_bug_id           A bug identifier.
 * @param int $p_uploader_user_id The user who uploaded the attachment.
 *
 * @return bool
 * @throws ClientException
 */
function file_dwg_can_download_dwg_attachments( $p_bug_id, $p_uploader_user_id = null ) {
	return file_dwg_can_view_or_download( 'download', $p_bug_id, $p_uploader_user_id );
}

/**
 * Check if the current user can download attachments for the specified bug note.
 *
 * @param int $p_bugnote_id       A bugnote identifier.
 * @param int $p_uploader_user_id The user who uploaded the attachment.
 *
 * @return bool
 * @throws ClientException
 */
function file_dwg_can_download_dwgnote_attachments( $p_bugnote_id, $p_uploader_user_id = null ) {
	if( $p_bugnote_id == 0 ) {
		return true;
	}
	$t_bug_id = dwgnote_get_field( $p_bugnote_id, 'dwg_id' );
	return file_dwg_can_view_or_download( 'download', $t_bug_id, $p_uploader_user_id, $p_bugnote_id );
}

/**
 * Check if the current user can delete attachments from the specified bug.
 *
 * @param int $p_bug_id           A bug identifier.
 * @param int $p_uploader_user_id A user identifier.
 *
 * @return bool
 * @throws ClientException
 */
function file_dwg_can_delete_dwg_attachments( $p_bug_id, $p_uploader_user_id = null ) {
	if( dwg_is_readonly( $p_bug_id ) ) {
		return false;
	}
	$t_uploaded_by_me = auth_get_current_user_id() === $p_uploader_user_id;
	$t_can_delete = access_has_dwg_level( config_get( 'delete_attachments_threshold' ), $p_bug_id );
	return $t_can_delete || ( $t_uploaded_by_me && config_get( 'allow_delete_own_attachments' ) );
}

/**
 * Get icon corresponding to the specified filename.
 *
 * @param string $p_display_filename Filename.
 *
 * @return array Associative array with "url" and "alt" text.
 */
function file_dwg_get_icon_url( $p_display_filename ) {
	$t_file_type_icons = config_get_global( 'file_type_icons' );

	$t_ext = mb_strtolower( pathinfo( $p_display_filename, PATHINFO_EXTENSION ) );
	if( is_blank( $t_ext ) || !isset( $t_file_type_icons[$t_ext] ) ) {
		$t_ext = '?';
	}

	return array(
		'url' => $t_file_type_icons[$t_ext],
		'alt' => $t_ext == '?' ? lang_get( 'unknown_file_extension' ) : $t_ext
	);
}

/**
 * Combines a path and a file name making sure that the separator exists.
 *
 * @param string $p_path     The path.
 * @param string $p_filename The file name.
 *
 * @return string The combined full path.
 */
function file_dwg_path_combine( $p_path, $p_filename ) {
	$t_path = rtrim( $p_path, '/\\' ) . DIRECTORY_SEPARATOR;

	$t_path .= $p_filename;

	return $t_path;
}

/**
 * Normalizes the disk file path.
 *
 * Based on the following algorithm:
 * 1. If disk file exists, then return as is.
 * 2. If not, and a project path is available, then check with that, if exists return it.
 * 3. If not, then use default upload path, then check with that, if exists return it.
 * 4. If disk file does not include a path, then return expected path based on project path or default path.
 * 5. Otherwise return as is.
 *
 * @param string  $p_diskfile   The disk file (full path or just filename).
 * @param int $p_project_id The project id - shouldn't be 0 (ALL_PROJECTS).
 *
 * @return string The normalized full path.
 */
function file_dwg_normalize_attachment_path( $p_diskfile, $p_project_id ) {
	if( file_exists( $p_diskfile ) ) {
		return $p_diskfile;
	}

	$t_basename = basename( $p_diskfile );

	$t_expected_file_path = '';

	if( $p_project_id != ALL_PROJECTS ) {
		$t_path = project_get_field( $p_project_id, 'file_path' );
		if( !is_blank( $t_path ) ) {
			$t_diskfile = file_dwg_path_combine( $t_path, $t_basename );

			if( file_exists( $t_diskfile ) ) {
				return $t_diskfile;
			}

			# if we don't find the file, then this is the path we want to return.
			$t_expected_file_path = $t_diskfile;
		}
	}

	$t_path = config_get_global( 'absolute_path_default_upload_folder' );
	if( !is_blank( $t_path ) ) {
		$t_diskfile = file_dwg_path_combine( $t_path, $t_basename );

		if( file_exists( $t_diskfile ) ) {
			return $t_diskfile;
		}

		# if the expected path not set to project directory, then set it to default directory.
		if( is_blank( $t_expected_file_path ) ) {
			$t_expected_file_path = $t_diskfile;
		}
	}

	# if diskfile doesn't include a path, then use the expected filename.
	if( ( strstr( $p_diskfile, DIRECTORY_SEPARATOR ) === false ||
	       strstr( $p_diskfile, '\\' ) === false ) &&
	     !is_blank( $t_expected_file_path ) ) {
	    return $t_expected_file_path;
	}

	# otherwise return as is.
	return $p_diskfile;
}

/**
 * Gets an array of attachments that are visible to the currently logged in user.
 *
 * Each element of the array contains the following:
 * - display_name - The attachment display name (i.e. file name dot extension)
 * - size - The attachment size in bytes.
 * - date_added - The date where the attachment was added.
 * - can_download - true: logged in user has access to download the attachment, false: otherwise.
 * - diskfile - The name of the file on disk.  Typically this is a hash without an extension.
 * - download_url - The download URL for the attachment (only set if can_download is true).
 * - exists - Applicable for DISK attachments.  true: file exists, otherwise false.
 * - can_delete - The logged in user can delete the attachments.
 * - preview - true: the attachment should be previewable, otherwise false.
 * - type - Can be "image", "text" or empty for other types.
 * - alt - The alternate text to be associated with the icon.
 * - icon - array with icon information, contains 'url' and 'alt' elements.
 *
 * @param int $p_bug_id A bug identifier.
 *
 * @return array
 * @throws ClientException
 */
function file_dwg_get_visible_attachments( $p_bug_id ) {
	$t_attachment_rows = dwg_get_attachments( $p_bug_id );
	$t_visible_attachments = array();

	$t_attachments_count = count( $t_attachment_rows );
	if( $t_attachments_count === 0 ) {
		return $t_visible_attachments;
	}

	$t_attachments = array();

	$t_preview_text_ext = config_get( 'preview_text_extensions' );
	$t_preview_image_ext = config_get( 'preview_image_extensions' );

	foreach( $t_attachment_rows as $t_row ) {
		$t_user_id = (int)$t_row['user_id'];
		$t_attachment_note_id = (int)$t_row['dwgnote_id'];

		if( !file_dwg_can_view_dwg_attachments( $p_bug_id, $t_user_id )
		|| !file_dwg_can_view_dwgnote_attachments( $t_attachment_note_id, $t_user_id, $p_bug_id )
		) {
			continue;
		}

		$t_id = (int)$t_row['id'];
		$t_filename = $t_row['filename'];
		$t_filesize = (int)$t_row['filesize'];
		$t_diskfile = file_dwg_normalize_attachment_path( $t_row['diskfile'], dwg_get_field( $p_bug_id, 'project_id' ) );
		$t_date_added = $t_row['date_added'];

		$t_attachment = array();
		$t_attachment['id'] = $t_id;
		$t_attachment['user_id'] = $t_user_id;
		$t_attachment['display_name'] = file_dwg_get_display_name( $t_filename );
		$t_attachment['size'] = $t_filesize;
		$t_attachment['date_added'] = $t_date_added;
		$t_attachment['diskfile'] = $t_diskfile;
		$t_attachment['file_type'] = $t_row['file_type'];
		$t_attachment['dwgnote_id'] = $t_attachment_note_id;

		$t_attachment['can_download'] = file_dwg_can_download_dwg_attachments( $p_bug_id, $t_user_id );
		$t_attachment['can_delete'] = file_dwg_can_delete_dwg_attachments( $p_bug_id, $t_user_id );

		if( $t_attachment['can_download'] ) {
			$t_attachment['download_url'] = 'file_download.php?file_id=' . $t_id . '&type=dwg';
		}

		$t_attachment['exists'] = config_get( 'dwg_upload_method' ) != DISK || file_exists( $t_diskfile );
		$t_attachment['icon'] = file_dwg_get_icon_url( $t_attachment['display_name'] );

		$t_attachment['preview'] = false;
		$t_attachment['type'] = '';

		$t_ext = strtolower( pathinfo( $t_attachment['display_name'], PATHINFO_EXTENSION ) );
		$t_attachment['alt'] = $t_ext;

		if( $t_attachment['exists'] && $t_attachment['can_download'] && $t_filesize != 0 ) {
			$t_preview = $t_filesize <= config_get( 'preview_attachments_inline_max_size' );

			if( stripos( $t_attachment['file_type'], 'text/' ) === 0 || in_array( $t_ext, $t_preview_text_ext, true ) ) {
				$t_attachment['preview'] = $t_preview;
				$t_attachment['type'] = 'text';
			} else if( stripos( $t_attachment['file_type'], 'image/' ) === 0 || in_array( $t_ext, $t_preview_image_ext, true ) ) {
				$t_attachment['preview'] = $t_preview;
				$t_attachment['type'] = 'image';
			} else if( stripos( $t_attachment['file_type'], 'audio/' ) === 0 ) {
				$t_attachment['preview'] = $t_preview;
				$t_attachment['type'] = 'audio';
			} else if( stripos( $t_attachment['file_type'], 'video/' ) === 0 ) {
				$t_attachment['preview'] = $t_preview;
				$t_attachment['type'] = 'video';
			}
		}

		$t_attachments[] = $t_attachment;
	}

	return $t_attachments;
}

/**
 * Delete all files that are associated with the given bug.
 * 
 * @param int $p_bug_id A bug identifier.
 *                          
 * @return bool
 * @throws ClientException
 */
function file_dwg_delete_attachments( $p_bug_id ) {
	$t_method = config_get( 'dwg_upload_method' );

	# Delete files from disk
	db_param_push();
	$t_query = 'SELECT diskfile, filename FROM {dwg_file} WHERE dwg_id=' . db_param();
	$t_result = db_query( $t_query, array( $p_bug_id ) );

	$t_file_count = db_num_rows( $t_result );
	if( 0 == $t_file_count ) {
		return true;
	}

	if( DISK == $t_method ) {
		for( $i = 0; $i < $t_file_count; $i++ ) {
			$t_row = db_fetch_array( $t_result );

			$t_local_diskfile = file_dwg_normalize_attachment_path( $t_row['diskfile'], dwg_get_field( $p_bug_id, 'project_id' ) );
			file_dwg_delete_local( $t_local_diskfile );
		}
	}

	# Delete the corresponding db records
	db_param_push();
	$t_query = 'DELETE FROM {dwg_file} WHERE dwg_id=' . db_param();
	db_query( $t_query, array( $p_bug_id ) );

	# db_query() errors on failure so:
	return true;
}

/**
 * Delete all files that are associated with the given bug note.
 * 
 * @param int $p_bug_id     A bug identifier.
 * @param int $p_bugnote_id A bugnote identifier.
 *
 * @return bool
 * @throws ClientException
 */
function file_dwg_delete_dwgnote_attachments( $p_bug_id, $p_bugnote_id ) {
	db_param_push();
	$t_query = 'SELECT id, diskfile, filename FROM {dwg_file} WHERE dwg_id=' . db_param() . ' AND dwgnote_id=' . db_param();
	$t_result = db_query( $t_query, array( $p_bug_id, $p_bugnote_id ) );

	while( $t_row = db_fetch_array( $t_result ) ) {
		file_dwg_delete( (int)$t_row['id'], 'document', $p_bugnote_id );
	}

	# db_query() errors on failure so:
	return true;
}

/**
 * Link the specified file to the specified bugnote.
 * 
 * @param int $p_file_id The file id.
 * @param int $p_bugnote_id A bugnote identifier.
 *
 * @return void
 */
function file_dwg_link_to_dwgnote( $p_file_id, $p_bugnote_id ) {
	db_param_push();

	$t_query = 'UPDATE {dwg_file} SET dwgnote_id=' . db_param() . ' WHERE id=' . db_param();
	db_query( $t_query, array( $p_bugnote_id, $p_file_id ) );
}

/**
 * Delete files by project.
 *
 * @param int $p_project_id A project identifier.
 *
 * @return void
 */
function file_dwg_delete_project_files( $p_project_id ) {
	$t_method = config_get( 'dwg_upload_method' );

	# Delete the file physically (if stored via DISK)
	if( DISK == $t_method ) {
		# Delete files from disk
		db_param_push();
		$t_query = 'SELECT diskfile, filename FROM {project_file} WHERE project_id=' . db_param();
		$t_result = db_query( $t_query, array( (int)$p_project_id ) );

		$t_file_count = db_num_rows( $t_result );

		for( $i = 0;$i < $t_file_count;$i++ ) {
			$t_row = db_fetch_array( $t_result );

			$t_local_diskfile = file_dwg_normalize_attachment_path( $t_row['diskfile'], $p_project_id );
			file_dwg_delete_local( $t_local_diskfile );
		}
	}

	# Delete the corresponding database records
	db_param_push();
	$t_query = 'DELETE FROM {project_file} WHERE project_id=' . db_param();
	db_query( $t_query, array( (int)$p_project_id ) );
}

/**
 * Delete a local file even if it is read-only.
 *
 * @param string $p_filename File name.
 *
 * @return void
 */
function file_dwg_delete_local( $p_filename ) {
	if( file_exists( $p_filename ) ) {
		chmod( $p_filename, 0775 );
		unlink( $p_filename );
	}
}

/**
 * Return the specified field value.
 *
 * @param int    $p_file_id    File identifier.
 * @param string $p_field_name Database field name to retrieve.
 * @param string $p_table      Database table name.
 *
 * @return string
 */
function file_dwg_get_field( $p_file_id, $p_field_name, $p_table = 'dwg' ) {
	$t_bug_file_table = db_get_table( $p_table . '_file' );
	if( !db_field_exists( $p_field_name, $t_bug_file_table ) ) {
		trigger_error( ERROR_DB_FIELD_NOT_FOUND, ERROR );
	}

	db_param_push();
	$t_query = 'SELECT ' . $p_field_name . ' FROM ' . $t_bug_file_table . ' WHERE id=' . db_param();
	$t_result = db_query( $t_query, array( (int)$p_file_id ), 1 );

	return db_result( $t_result );
}

/**
 * Return the storage backend for PRIMARY registered documents.
 *
 * The primary document is definitionally the revision-controlled artefact, so
 * it is stored exclusively in git — there is no configurable method for it
 * (git is an install prerequisite; see doc/git/GIT_SOLUTION_SPACE.md A2).
 * $g_dwg_upload_method governs document ATTACHMENTS only — see
 * file_dwg_get_attachment_storage_backend().
 *
 * @return FileStorageBackendInterface
 */
function file_dwg_get_storage_backend(): FileStorageBackendInterface {
	return new GitFileStorageBackend();
}

/**
 * Return the storage backend for document ATTACHMENTS.
 *
 * The GIT backend is reserved for the primary registered document, which is the
 * only revision-controlled artefact.  Attachments are Doctis-specific
 * "assisting metadata" and are never stored in git: when $g_dwg_upload_method is
 * GIT they fall back to DATABASE, mirroring how bug attachments behave in
 * file_api.php.  DISK and DATABASE are honoured as-is.
 *
 * @return FileStorageBackendInterface
 * @throws ServiceException on unknown dwg_upload_method
 */
function file_dwg_get_attachment_storage_backend(): FileStorageBackendInterface {
	switch( config_get( 'dwg_upload_method' ) ) {
		case DISK:
			return new DiskFileStorageBackend();
		case DATABASE:
		case GIT:
			return new DatabaseFileStorageBackend();
		default:
			throw new \Mantis\Exceptions\ServiceException( 'Unknown file upload method', ERROR_GENERIC );
	}
}

# =============================================================================
# Project → repository resolution wrappers
#
# Repositories are first-class entities ({repository} table) managed by
# core/repository_api.php; a project resolves to a repository through its
# {project_repository} link or by inheriting from an ancestor project.  These
# wrappers keep the historical dwg_project_* call surface: they resolve the
# project to its repository and delegate.  Never derive a repo path from a
# project name anywhere else.
# =============================================================================

/**
 * Repository id a project's documents resolve to.  With $p_create, a
 * repository is created at the top of the project tree when none exists yet.
 *
 * @param int  $p_project_id
 * @param bool $p_create
 * @return int  Repository id, or 0 when none exists and $p_create is false.
 */
function dwg_project_repository_id( int $p_project_id, bool $p_create = false ): int {
	return $p_create
		? repository_id_for_project_or_create( $p_project_id )
		: repository_id_for_project( $p_project_id );
}

/**
 * Canonical repository basename for a project's repository: "<slug>-r<id>".
 *
 * @param int $p_project_id
 * @return string  e.g. "example-r1", or '' when the project has no repository.
 */
function dwg_project_repo_basename( int $p_project_id ): string {
	$t_repo_id = repository_id_for_project( $p_project_id );
	return $t_repo_id > 0 ? repository_basename( $t_repo_id ) : '';
}

/**
 * Absolute path to the bare repository a project's documents resolve to.
 *
 * @param int $p_project_id
 * @return string  e.g. "/var/git/doctis/example-r1.git", or '' when the
 *                 project has no repository (callers' is_dir() checks fail
 *                 gracefully).
 */
function dwg_project_bare_repo_path( int $p_project_id ): string {
	$t_repo_id = repository_id_for_project( $p_project_id );
	return $t_repo_id > 0 ? repository_bare_path( $t_repo_id ) : '';
}

/**
 * Absolute path to the server working tree for a project's repository.
 *
 * @param int $p_project_id
 * @return string  e.g. "/var/www/doctis/worktrees/example-r1", or '' when
 *                 the project has no repository.
 */
function dwg_project_worktree_path( int $p_project_id ): string {
	$t_repo_id = repository_id_for_project( $p_project_id );
	return $t_repo_id > 0 ? repository_worktree_path( $t_repo_id ) : '';
}

/**
 * Refresh the cosmetic slug of repositories owned by a project after a
 * rename.  Called from project_update(); delegates to
 * repository_rename_for_owner_project().
 *
 * @param int $p_project_id
 * @return void
 */
function dwg_project_repo_rename( int $p_project_id ): void {
	repository_rename_for_owner_project( $p_project_id );
}

/**
 * Bring a project working tree up to date with its bare repository before a
 * server-side commit.
 *
 * With remote push enabled, the bare repo advances independently of the
 * server worktree; committing on a stale worktree would fail its push with a
 * non-fast-forward rejection.  fetch + reset --hard origin/<branch> also
 * discards any orphan commit left by a previously failed store (a store whose
 * push failed never created a DB row, so nothing recorded is lost).
 *
 * Fetch even for an unborn local branch: the bare repository may now have
 * its first composition commit. A genuinely empty remote remains untouched.
 * Failures are silent: the subsequent commit/push surfaces any
 * real problem with full error context.
 *
 * @param string $p_worktree  Absolute path to the working tree.
 * @return void
 */
function dwg_git_worktree_sync( string $p_worktree ): void {
	$t_branch = trim( (string)shell_exec(
		'git -C ' . escapeshellarg( $p_worktree ) . ' symbolic-ref --quiet --short HEAD 2>/dev/null'
	) );
	if( $t_branch === '' || $t_branch === 'HEAD' ) {
		return;
	}
	exec( 'git -C ' . escapeshellarg( $p_worktree ) . ' fetch origin 2>&1', $t_out, $t_rc );
	if( $t_rc !== 0 ) {
		return;
	}
	$t_remote = 'origin/' . $t_branch;
	exec(
		'git -C ' . escapeshellarg( $p_worktree ) .
		' rev-parse --verify --quiet ' . escapeshellarg( $t_remote ) . ' 2>&1',
		$t_out, $t_rc
	);
	if( $t_rc !== 0 ) {
		return;
	}
	exec(
		'git -C ' . escapeshellarg( $p_worktree ) .
		' reset --hard ' . escapeshellarg( $t_remote ) . ' 2>&1',
		$t_out, $t_rc
	);
}

/**
 * Pin an approved commit as a permanent server-managed git ref:
 *
 *   refs/doctis/approved/<dwg_id>/<sequence>  →  <sha>
 *
 * This keeps the commit reachable regardless of later branch history and
 * provides an out-of-band approval record that does not depend on the Doctis
 * DB.  Refs under refs/doctis/ are rejected by the pre-receive hook, so
 * clients cannot alter them; server-side update-ref bypasses hooks.
 *
 * Idempotent: no new ref is written when the latest pin for the document
 * already points at the given SHA.  No-op when the GIT backend is inactive,
 * the SHA is malformed, or the commit is not present in the repository.
 *
 * @param int    $p_dwg_id
 * @param string $p_sha  Full 40-character commit SHA.
 * @return void
 */
function file_dwg_git_pin_approved( int $p_dwg_id, string $p_sha ): void {
	if( !preg_match( '/^[0-9a-f]{40}$/i', $p_sha ) ) {
		return;
	}
	$t_project_id = dwg_get_field( $p_dwg_id, 'project_id' );
	$t_bare       = dwg_project_bare_repo_path( $t_project_id );
	if( $t_bare === '' || !is_dir( $t_bare ) ) {
		return;
	}

	exec(
		'git --git-dir=' . escapeshellarg( $t_bare ) .
		' cat-file -e ' . escapeshellarg( $p_sha . '^{commit}' ) . ' 2>/dev/null',
		$t_out, $t_rc
	);
	if( $t_rc !== 0 ) {
		return;
	}

	# Highest existing sequence and the SHA it points at.  for-each-ref sorts
	# lexically ("10" < "2"), so the maximum is computed numerically here.
	$t_prefix = 'refs/doctis/approved/' . $p_dwg_id . '/';
	$t_list   = trim( (string)shell_exec(
		'git --git-dir=' . escapeshellarg( $t_bare ) .
		' for-each-ref --format="%(refname) %(objectname)" ' .
		escapeshellarg( rtrim( $t_prefix, '/' ) ) . ' 2>/dev/null'
	) );
	$t_max        = 0;
	$t_latest_sha = '';
	if( $t_list !== '' ) {
		foreach( explode( "\n", $t_list ) as $t_line ) {
			$t_parts = explode( ' ', trim( $t_line ), 2 );
			if( count( $t_parts ) !== 2 ) {
				continue;
			}
			$t_seq = (int)substr( $t_parts[0], strlen( $t_prefix ) );
			if( $t_seq > $t_max ) {
				$t_max        = $t_seq;
				$t_latest_sha = trim( $t_parts[1] );
			}
		}
	}
	if( strtolower( $t_latest_sha ) === strtolower( $p_sha ) ) {
		return;
	}

	exec(
		'git --git-dir=' . escapeshellarg( $t_bare ) .
		' update-ref ' . escapeshellarg( $t_prefix . ( $t_max + 1 ) ) . ' ' . escapeshellarg( $p_sha ) . ' 2>&1',
		$t_out, $t_rc
	);
}

/**
 * Delete File.
 *
 * @param int    $p_file_id    File identifier.
 * @param string $p_table      Table identifier.
 * @param int    $p_bugnote_id The bugnote id the file is attached to or 0 if
 *                             attached to issue.
 *
 * @return bool
 * @throws ClientException
 */
function file_dwg_delete( $p_file_id, $p_table = 'dwg', $p_bugnote_id = 0 ) {
	$c_file_id  = (int)$p_file_id;
	$t_filename = file_dwg_get_field( $p_file_id, 'filename', $p_table );
	$t_diskfile = file_dwg_get_field( $p_file_id, 'diskfile', $p_table );
	$t_dwg_id   = (int)file_dwg_get_field( $p_file_id, 'dwg_id', $p_table );

	# Resolve project_id through the document record (works for both table types)
	$t_project_id = (int)dwg_get_field( $t_dwg_id, 'project_id' );

	file_dwg_get_attachment_storage_backend()->delete( $t_diskfile, $t_project_id, array(
		'dwg_id'   => $t_dwg_id,
		'filename' => $t_filename,
		'user_id'  => auth_get_current_user_id(),
	) );

	if( 'document' == $p_table ) {
		# log file deletion
		history_dwg_log_event_special( $t_dwg_id, FILE_DELETED, file_dwg_get_display_name( $t_filename ), $p_bugnote_id );
	}

	$t_file_table = db_get_table( $p_table . '_file' );
	db_param_push();
	$t_query = 'DELETE FROM ' . $t_file_table . ' WHERE id=' . db_param();
	db_query( $t_query, array( $c_file_id ) );
	return true;
}

/**
 * File type check.
 *
 * @param string $p_file_name File name.
 *
 * @return bool
 */
function file_dwg_type_check( $p_file_name ) {
	$t_allowed_files = config_get( 'allowed_files' );
	$t_disallowed_files = config_get( 'disallowed_files' );

	# grab extension
	$t_extension = pathinfo( $p_file_name, PATHINFO_EXTENSION );

	# check against disallowed files
	if( !is_blank( $t_disallowed_files ) ) {
		$t_disallowed_arr = explode( ',', $t_disallowed_files );
		foreach( $t_disallowed_arr as $t_val ) {
			if( 0 == strcasecmp( $t_val, $t_extension ) ) {
				return false;
			}
		}
	}

	# if the allowed list is not populated then the file must be allowed
	if( is_blank( $t_allowed_files ) ) {
		return true;
	}

	# check against allowed files
	$t_allowed_arr = explode( ',', $t_allowed_files );
	foreach( $t_allowed_arr as $t_val ) {
		if( 0 == strcasecmp( $t_val, $t_extension ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Clean up the file name.
 *
 * Removes sensitive characters, replacing them with underscores.
 *
 * @param string $p_filename File name.
 *
 * @return string
 */
function file_dwg_clean_name( $p_filename ) {
	return preg_replace( '/[\/*?"<>| :&]/', '_', $p_filename );
}

/**
 * Generate a unique string for a given file path.
 *
 * 32 characters hash to be used as the identifier for the file.
 *
 * @param string $p_filepath File path.
 *
 * @return string
 * @throws Exception If no randomness source available.
 */
function file_dwg_generate_unique_name( $p_filepath ) {
	do {
		$t_string = md5( random_bytes( 32 ) );
	} while( !_diskfile_is_name_unique( $t_string, $p_filepath ) );

	return $t_string;
}

/**
 * Validates that the given disk file name identifier is unique.
 *
 * Checking both in the DB tables (bug and project) and on disk.
 * This ensures that in case a file has been deleted from disk but its record
 * remains in the DB, we never get in a situation where the DB points to a file
 * which is not the originally uploaded one.
 *
 * @param string $p_name     File name.
 * @param string $p_filepath File path.
 *
 * @return bool true if unique
 */
function _diskfile_is_name_unique( $p_name, $p_filepath ) {
	$c_name = $p_filepath . $p_name;

	db_param_push();
	$t_query = 'SELECT count(*)
		FROM (
			SELECT diskfile FROM {dwg_file} WHERE diskfile=' . db_param() . '
			UNION
			SELECT diskfile FROM {project_file} WHERE diskfile=' . db_param() . '
			) f';
	$t_result = db_query( $t_query, array( $c_name, $c_name) );
	$t_count = db_result( $t_result );

	return ( $t_count == 0 ) && !file_exists( $c_name );
}

/**
 * Validates that the given file name is unique in the given context.
 *
 * We don't allow multiple attachments with the same name for a given bug or project.
 *
 * @param string $p_name   File name.
 * @param int    $p_bug_id A bug identifier (not used for project files).
 * @param string $p_table  Optional file table to check: 'project' or 'bug' (default).
 *
 * @return bool true if unique
 */
function file_dwg_is_name_unique( $p_name, $p_bug_id, $p_table = 'dwg' ) {
	$t_file_table = db_get_table( "{$p_table}_file" );

	db_param_push();
	$t_query = 'SELECT COUNT(*) FROM ' . $t_file_table . ' WHERE filename=' . db_param();
	$t_param = array( $p_name );
	if( $p_table == 'document' ) {
		$t_query .= ' AND dwg_id=' . db_param();
		$t_param[] = $p_bug_id;
	}

	$t_result = db_query( $t_query, $t_param );
	$t_count = db_result( $t_result );

	return ( $t_count == 0 );
}

/**
 * Add a file to the system using the configured storage method.
 *
 * If file was not uploaded by the browser standard POST method, set value
 * for key `browser_upload` on $p_file to false.  Otherwise, the file_add()
 * operation will fail.
 *
 * @param int    $p_bug_id          The bug id (should be 0 when adding project
 *                                  doc).
 * @param array  $p_file            The uploaded file info, as retrieved from
 *                                  gpc_get_file().
 * @param string $p_table           Either 'bug' or 'project' depending on
 *                                  attachment type.
 * @param string $p_title           File title.
 * @param string $p_desc            File description.
 * @param int    $p_user_id         User id (defaults to current user).
 * @param int    $p_date_added      Date added.
 * @param bool   $p_skip_bug_update Skip bug last modification update (useful
 *                                  when importing bug attachments).
 * @param int    $p_bugnote_id      The bugnote id or 0 if associated with the
 *                                  issue.
 *
 * @return array The file info array (keys: name, size)
 * @throws ClientException
 * @throws ServiceException
 * @throws Exception
 */
function file_dwg_add( $p_bug_id, array $p_file, $p_table = 'dwg', $p_title = '', $p_desc = '', $p_user_id = null, $p_date_added = 0, $p_skip_bug_update = false, $p_bugnote_id = 0 ) {
	$t_file_info = array();

	if( !isset( $p_file['error'] ) ) {
		$p_file['error'] = UPLOAD_ERR_OK;
	}

	if( !isset( $p_file['browser_upload'] ) ) {
		$p_file['browser_upload'] = true;
	}

	$t_tmp_file = $p_file['tmp_name'];

	# Override passed value with one detected by PHP (if available).
	# If PHP can't detect it, then use supplied value.
	# If no value supplied, then default to a reasonable value.
	# The value will be overridden by PHP anyway if content type is
	# known at rendering time.
	$t_type = file_dwg_get_mime_type( $t_tmp_file );
	if( $t_type !== false ) {
		$p_file['type'] = $t_type;
	} else if( !isset( $p_file['type'] ) ) {
		$p_file['type'] = 'application/octet-stream';
	}

	file_dwg_ensure_uploaded( $p_file );
	$t_file_name = $p_file['name'];

	if( strlen( $t_file_name ) > DB_FIELD_SIZE_FILENAME ) {
		throw new ClientException(
			sprintf( "Filename '%s' is too long", $t_file_name ),
			ERROR_FILE_NAME_TOO_LONG,
			array( $t_file_name )
		);
	}

	if( !file_dwg_type_check( $t_file_name ) ) {
		throw new ClientException(
			sprintf( "File '%s' type not allowed", $t_file_name ),
			ERROR_FILE_NOT_ALLOWED
		);
	}

	$t_org_filename = $t_file_name;
	$t_suffix_id = 1;

	while( !file_dwg_is_name_unique( $t_file_name, $p_bug_id ) ) {
		$t_suffix_id++;

		$t_dot_index = strripos( $t_org_filename, '.' );
		if( $t_dot_index === false ) {
			$t_file_name = $t_org_filename . '-' . $t_suffix_id;
		} else {
			$t_extension = substr( $t_org_filename, $t_dot_index, strlen( $t_org_filename ) - $t_dot_index );
			$t_file_name = substr( $t_org_filename, 0, $t_dot_index ) . '-' . $t_suffix_id . $t_extension;
		}
	}

	$t_file_info['name'] = $t_file_name;
	antispam_check();

	$t_file_size = filesize( $t_tmp_file );
	if( 0 == $t_file_size ) {
		throw new ClientException(
			sprintf( "File '%s' not uploaded", $t_file_name ),
			ERROR_FILE_NO_UPLOAD_FAILURE );
	}

	$t_file_info['size'] = $t_file_size;

	$t_max_file_size = (int)min( ini_get_number( 'upload_max_filesize' ), ini_get_number( 'post_max_size' ), config_get( 'max_file_size' ) );
	if( $t_file_size > $t_max_file_size ) {
		throw new ClientException(
			sprintf( "File '%s' too big", $t_file_name ),
			ERROR_FILE_TOO_BIG );
	}

	if( 'dwg' == $p_table ) {
		$t_project_id = dwg_get_field( $p_bug_id, 'project_id' );
		$t_id = (int)$p_bug_id;
	} else {
		$t_project_id = helper_get_current_project();
		$t_id = $t_project_id;
	}

	if( $p_user_id === null ) {
		$p_user_id = auth_get_current_user_id();
	}

	if( $p_date_added <= 0 ) {
		$p_date_added = db_now();
	}

	if( $t_project_id == ALL_PROJECTS ) {
		$t_file_path = config_get_global( 'absolute_path_default_upload_folder' );
	} else {
		$t_file_path = project_get_field( $t_project_id, 'file_path' );
		if( is_blank( $t_file_path ) ) {
			$t_file_path = config_get_global( 'absolute_path_default_upload_folder' );
		}
	}

	$t_unique_name = file_dwg_generate_unique_name( $t_file_path );

	$t_stored = file_dwg_get_attachment_storage_backend()->store(
		$t_tmp_file,
		$t_file_size,
		$t_unique_name,
		$t_file_path,
		$p_file['browser_upload'],
		array(
			'project_id' => $t_project_id,
			'dwg_id'     => $p_bug_id,
			'filename'   => $t_file_name,
			'user_id'    => $p_user_id,
		)
	);
	$t_unique_name = $t_stored['diskfile'];
	$t_file_path   = $t_stored['folder'];
	$c_content     = $t_stored['content'];

	$t_file_table = db_get_table( $p_table . '_file' );
	$t_id_col = $p_table . '_id';

	db_param_push();

	$t_param = array(
		$t_id_col     => $t_id,
		'title'       => $p_title,
		'description' => $p_desc,
		'diskfile'    => $t_unique_name,
		'filename'    => $t_file_name,
		'folder'      => $t_file_path,
		'filesize'    => $t_file_size,
		'file_type'   => $p_file['type'],
		'date_added'  => $p_date_added,
		'user_id'     => (int)$p_user_id
	);
	if( 'document' == $p_table ) {
		$t_param['dwgnote_id'] = is_null( $p_bugnote_id ) ? null : (int)$p_bugnote_id;
	}
	# Oracle has to update BLOBs separately
	if( !db_is_oracle() ) {
		$t_param['content'] = $c_content;
	}

	$t_query_param = db_param();
	for( $i = 1; $i < count( $t_param ); $i++ ) {
		$t_query_param .= ', ' . db_param();
	}

	$t_query = 'INSERT INTO ' . $t_file_table . '
		( ' . implode( ', ', array_keys( $t_param ) ) . ' )
	VALUES
		( ' . $t_query_param . ' )';
	db_query( $t_query, array_values( $t_param ) );

	$t_file_info['id'] = db_insert_id( $t_file_table );

	if( db_is_oracle() ) {
		db_update_blob( $t_file_table, 'content', $c_content, "diskfile='$t_unique_name'" );
	}

	if( 'dwg' == $p_table ) {
		# update the last_updated date
		if( !$p_skip_bug_update ) {
			dwg_update_date( $p_bug_id );
		}

		# log file added to bug history
		history_dwg_log_event_special( $p_bug_id, FILE_ADDED, $t_file_name, $p_bugnote_id );
	}

	return $t_file_info;
}

/**
 * Return true if file uploading is enabled, false otherwise.
 *
 * Checks both our config and PHP's.
 *
 * @return bool
 */
function file_dwg_is_uploading_enabled() {
	return ini_get_bool( 'file_uploads' )
		&& ( ON == config_get( 'allow_file_upload' ) );
}

/**
 * Check if the user can upload files for this project.
 *
 * the project defaults to the current project and the user to the current user
 *
 * @param int $p_project_id A project identifier.
 * @param int $p_user_id    A user identifier.
 *
 * @return bool True if user can upload, false otherwise
 */
function file_dwg_allow_project_upload( $p_project_id = null, $p_user_id = null ) {
	if( null === $p_project_id ) {
		$p_project_id = helper_get_current_project();
	}
	if( null === $p_user_id ) {
		$p_user_id = auth_get_current_user_id();
	}
	return( file_is_uploading_enabled() && ( access_has_project_level( config_get( 'upload_project_file_threshold' ), $p_project_id, $p_user_id ) ) );
}

/**
 * Check if the user can upload files for this bug.
 *
 * If the bug Id is null (default) we check whether the user can upload a file
 * to a new bug in the project.
 *
 * @param int $p_bug_id     A bug identifier.
 * @param int $p_user_id    A user identifier or null for the current user (default).
 * @param int $p_project_id The project id to check for or null for bug
 *                          project or current project.
 *
 * @return bool True if user can upload files, false otherwise.
 * @throws ClientException
 */
function file_dwg_allow_dwg_upload( $p_bug_id = null, $p_user_id = null, $p_project_id = null ) {
	if( null === $p_user_id ) {
		$p_user_id = auth_get_current_user_id();
	}

	# If uploads are disabled just return false
	if( !file_is_uploading_enabled() ) {
		return false;
	}

	if( null === $p_bug_id ) {
		# new bug
		$t_project_id = $p_project_id === null ? helper_get_current_project() : $p_project_id;

		# the user must be the creator if they're reporting a new bug
		$t_creator = true;
	} else {
		# existing bug
		$t_project_id = dwg_get_field( $p_bug_id, 'project_id' );

		# check if the user is the creator of the bug
		$t_creator = dwg_is_user_creator( $p_bug_id, $p_user_id );
	}

	if( $t_creator && ( ON == config_get( 'allow_creator_upload' ) ) ) {
		return true;
	}

	# Check the access level against the config setting
	return access_has_project_level( config_get( 'upload_dwg_file_threshold' ), $t_project_id, $p_user_id );
}

/**
 * Checks whether the specified upload path exists and is writable.
 *
 * @param string $p_upload_path Upload path.
 *
 * @return void
 * @throws ServiceException
 */
function file_dwg_ensure_valid_upload_path( $p_upload_path ) {
	if( !file_exists( $p_upload_path ) || !is_dir( $p_upload_path ) || !is_writable( $p_upload_path ) || !is_readable( $p_upload_path ) ) {
		throw new ServiceException(
			'Upload folder not valid',
			ERROR_FILE_INVALID_UPLOAD_PATH );
	}
}

/**
 * Ensure a file was uploaded.
 *
 * This function perform various checks for determining if the upload was
 * successful.
 *
 * @param array $p_file The uploaded file info, as retrieved from
 *                      gpc_get_file().
 *
 * @return void
 * @throws ClientException
 */
function file_dwg_ensure_uploaded( array $p_file ) {
	switch( $p_file['error'] ) {
		case UPLOAD_ERR_INI_SIZE:
		case UPLOAD_ERR_FORM_SIZE:
			throw new ClientException(
				sprintf( "File '%s' too big", $p_file['name'] ),
				ERROR_FILE_TOO_BIG );

		case UPLOAD_ERR_PARTIAL:
		case UPLOAD_ERR_NO_FILE:
			throw new ClientException(
				sprintf( "File '%s' upload failure", $p_file['name'] ),
				ERROR_FILE_NO_UPLOAD_FAILURE );
	}

	if( ( '' == $p_file['tmp_name'] ) || ( '' == $p_file['name'] ) ) {
		throw new ClientException(
			'File name or path is empty',
			ERROR_FILE_NO_UPLOAD_FAILURE );
	}

	if( !is_readable( $p_file['tmp_name'] ) ) {
		throw new ClientException( 'File is not readable', ERROR_UPLOAD_FAILURE );
	}
}

/**
 * Return instance of fileinfo class.
 *
 * @return finfo instance of finfo class.
 */
function file_dwg_create_finfo() {
	$t_info_file = config_get_global( 'fileinfo_magic_db_file' );

	if( is_blank( $t_info_file ) ) {
		$t_finfo = new finfo( FILEINFO_MIME );
	} else {
		$t_finfo = new finfo( FILEINFO_MIME, $t_info_file );
	}

	return $t_finfo;
}

/**
 * Get mime type for the specified file.
 *
 * @param string $p_file_path The file path.
 *
 * @return bool|string The mime type or false on failure.
 */
function file_dwg_get_mime_type( $p_file_path ) {
	if( !file_exists( $p_file_path ) ) {
		return false;
	}

	$t_finfo = file_dwg_create_finfo();
	return $t_finfo->file( $p_file_path );
}

/**
 * Get mime type for the specified content.
 *
 * @param string $p_content The content.
 *
 * @return bool|string The mime type or false on failure.
 */
function file_dwg_get_mime_type_for_content( $p_content ) {
	$t_finfo = file_dwg_create_finfo();
	return $t_finfo->buffer( $p_content );
}

/**
 * Get file content.
 *
 * @param int $p_file_id File identifier.
 * @param string  $p_type    File type (either 'bug' or 'doc').
 *
 * @return array|bool array containing file type and content or false on
 *                    failure to retrieve file
 * @throws ClientException
 */
function file_dwg_get_content( $p_file_id, $p_type = 'dwg' ) {
	# we handle the case where the file is attached to a bug
	# or attached to a project as a project doc.
	db_param_push();
	switch( $p_type ) {
		case 'dwg':
			$t_query = 'SELECT * FROM {dwg_file} WHERE id=' . db_param();
			break;
		case 'doc':
			$t_query = 'SELECT * FROM {project_file} WHERE id=' . db_param();
			break;
		default:
			return false;
	}

	$t_result = db_query( $t_query, array( $p_file_id ) );
	$t_row = db_fetch_array( $t_result );

	if( $p_type == 'dwg' ) {
		$t_project_id = dwg_get_field( $t_row['dwg_id'], 'project_id' );
	} else {
		$t_project_id = $t_row['dwg_id'];
	}

	return file_dwg_get_attachment_storage_backend()->retrieve( $t_row, $t_project_id );
}

/**
 * Move any attachments as needed when a bug is moved from project to project.
 *
 * @param int $p_bug_id        ID of bug containing attachments to be moved.
 * @param int $p_project_id_to Destination project ID for the bug.
 * @return void
 *
 * @throws ClientException
 * @throws ServiceException
 * @todo: this function can't cope with source or target storing attachments in DB
 */
function file_dwg_move_dwg_attachments( $p_bug_id, $p_project_id_to ) {
	$t_project_id_from = dwg_get_field( $p_bug_id, 'project_id' );
	if( $t_project_id_from == $p_project_id_to ) {
		return;
	}

	$t_method = config_get( 'dwg_upload_method' );
	if( $t_method != DISK ) {
		return;
	}

	if( !file_dwg_has_attachments( $p_bug_id ) ) {
		return;
	}

	$t_path_from = project_get_field( $t_project_id_from, 'file_path' );
	if( is_blank( $t_path_from ) ) {
		$t_path_from = config_get_global( 'absolute_path_default_upload_folder' );
	}
	file_dwg_ensure_valid_upload_path( $t_path_from );
	$t_path_to = project_get_field( $p_project_id_to, 'file_path' );
	if( is_blank( $t_path_to ) ) {
		$t_path_to = config_get_global( 'absolute_path_default_upload_folder' );
	}
	file_dwg_ensure_valid_upload_path( $t_path_to );
	if( $t_path_from == $t_path_to ) {
		return;
	}

	# Initialize the update query to update a single row
	$c_bug_id = (int)$p_bug_id;
	db_param_push();
	$t_query_disk_attachment_update = 'UPDATE {dwg_file}
	                                 SET folder=' . db_param() . '
	                                 WHERE dwg_id=' . db_param() . '
	                                 AND id =' . db_param();

	$t_attachment_rows = dwg_get_attachments( $p_bug_id );
	$t_attachments_count = count( $t_attachment_rows );
	for( $i = 0; $i < $t_attachments_count; $i++ ) {
		$t_row = $t_attachment_rows[$i];
		$t_basename = basename( $t_row['diskfile'] );

		$t_disk_file_name_from = file_dwg_path_combine( $t_path_from, $t_basename );
		$t_disk_file_name_to = file_dwg_path_combine( $t_path_to, $t_basename );

		if( !file_exists( $t_disk_file_name_to ) ) {
			chmod( $t_disk_file_name_from, 0775 );
			if( !rename( $t_disk_file_name_from, $t_disk_file_name_to ) ) {
				if( !copy( $t_disk_file_name_from, $t_disk_file_name_to ) ) {
					trigger_error( ERROR_FILE_MOVE_FAILED, ERROR );
				}
				file_dwg_delete_local( $t_disk_file_name_from );
			}
			chmod( $t_disk_file_name_to, config_get( 'attachments_file_permissions' ) );
			# Don't pop the parameters after query execution since we're in a loop
			db_query( $t_query_disk_attachment_update,
				array( $t_path_to, $c_bug_id, (int)$t_row['id'] ),
				-1, -1,
				false
			);
		} else {
			trigger_error( ERROR_FILE_DUPLICATE, ERROR );
		}
	}
	db_param_pop();
}

/**
 * Copies all attachments from the source bug to the destination bug
 *
 * Does not perform history logging and does not perform access checks.
 *
 * @param int $p_source_bug_id Source Bug.
 * @param int $p_dest_bug_id   Destination Bug.
 *
 * @return void
 * @throws ClientException
 * @throws Exception
 */
function file_dwg_copy_attachments( $p_source_bug_id, $p_dest_bug_id ) {
	db_param_push();
	$t_query = 'SELECT * FROM {dwg_file} WHERE dwg_id = ' . db_param();
	$t_result = db_query( $t_query, array( $p_source_bug_id ) );
	$t_count = db_num_rows( $t_result );

	$t_project_id = dwg_get_field( $p_source_bug_id, 'project_id' );

	for( $i = 0;$i < $t_count;$i++ ) {
		$t_bug_file = db_fetch_array( $t_result );

		# prepare the new diskfile name and then copy the file
		$t_source_file = $t_bug_file['folder'] . $t_bug_file['diskfile'];
		if( ( config_get( 'dwg_upload_method' ) == DISK ) ) {
			$t_source_file = file_dwg_normalize_attachment_path( $t_source_file, $t_project_id );
			$t_file_path = dirname( $t_source_file ) . DIRECTORY_SEPARATOR;
		} else {
			$t_file_path = $t_bug_file['folder'];
		}
		$t_new_diskfile_name = file_dwg_generate_unique_name( $t_file_path );
		$t_new_diskfile_location = $t_file_path . $t_new_diskfile_name;
		$t_new_file_name = file_dwg_get_display_name( $t_bug_file['filename'] );
		if( ( config_get( 'dwg_upload_method' ) == DISK ) ) {
			# Skip copy operation if file does not exist (i.e. target bug will have missing attachment)
			# @todo maybe we should trigger an error instead in this case ?
			if( file_exists( $t_source_file ) ) {
				copy( $t_source_file, $t_new_diskfile_location );
				chmod( $t_new_diskfile_location, config_get( 'attachments_file_permissions' ) );
			}
		}

		db_param_push();
		$t_query = 'INSERT INTO {dwg_file} (
				dwg_id, title, description, diskfile, filename, folder,
				filesize, file_type, date_added, user_id, content
			)
			VALUES ( '
			. db_param() . ', ' . db_param() . ', ' . db_param() . ', '
			. db_param() . ', ' . db_param() . ', ' . db_param() . ', '
			. db_param() . ', ' . db_param() . ', ' . db_param() . ', '
			. db_param() . ', ' . db_param() .
			')';
		db_query( $t_query, array(
			$p_dest_bug_id, $t_bug_file['title'], $t_bug_file['description'],
			$t_new_diskfile_name, $t_new_file_name, $t_file_path,
			$t_bug_file['filesize'], $t_bug_file['file_type'], $t_bug_file['date_added'],
			$t_bug_file['user_id'], $t_bug_file['content']
		) );
	}
}

/**
 * Returns a possibly override content type for a file name
 *
 * @param string $p_filename The filename of the file which will be downloaded.
 *
 * @return string the content type, or empty if it should not be overridden
 */
function file_dwg_get_content_type_override( $p_filename ) {
	global $g_file_download_content_type_overrides;

	$t_extension = pathinfo( $p_filename, PATHINFO_EXTENSION );

	if( isset( $g_file_download_content_type_overrides[$t_extension] ) ) {
		return $g_file_download_content_type_overrides[$t_extension];
	}

	return null;
}

/**
 * Return the maximum file size that can be uploaded.
 *
 * Checks both Mantis and PHP configured settings.
 *
 * @return int File size in bytes
 */
function file_dwg_get_max_file_size() {
	return (int)min(
		ini_get_number( 'upload_max_filesize' ),
		ini_get_number( 'post_max_size' ),
		config_get( 'max_file_size' )
	);
}

# =============================================================================
# Primary document file API  (Phase 2 — {dwg_primary_file} table)
# =============================================================================

/**
 * Describe a registered primary file in the document history.
 *
 * @param array|null $p_row Primary file row, or null before first registration
 * @return string
 */
function file_dwg_primary_history_value( $p_row ) {
	return $p_row === null ? '' : $p_row['git_sha'] . ' ' . $p_row['filename'];
}

/**
 * Return true if a primary document file exists for the given dwg.
 *
 * @param int $p_dwg_id
 * @return bool
 */
function file_dwg_primary_exists( $p_dwg_id ) {
	db_param_push();
	$t_query = 'SELECT COUNT(*) FROM {dwg_primary_file} WHERE dwg_id=' . db_param();
	$t_result = db_query( $t_query, array( (int)$p_dwg_id ) );
	return ( db_result( $t_result ) > 0 );
}

/**
 * Return the primary document file row for a dwg, or null if none exists.
 *
 * @param int $p_dwg_id
 * @return array|null
 */
function file_dwg_primary_get( $p_dwg_id ) {
	db_param_push();
	$t_query = 'SELECT * FROM {dwg_primary_file} WHERE dwg_id=' . db_param();
	$t_result = db_query( $t_query, array( (int)$p_dwg_id ) );
	$t_row = db_fetch_array( $t_result );
	return $t_row ? $t_row : null;
}

/** Return a staged replacement, if one exists. */
function file_dwg_primary_draft_get( $p_dwg_id ) {
	db_param_push();
	$t_result = db_query( 'SELECT * FROM {dwg_primary_draft} WHERE dwg_id=' . db_param(), array( (int)$p_dwg_id ) );
	$t_row = db_fetch_array( $t_result );
	return $t_row ?: null;
}

/**
 * Sanitise a repo-relative document path.
 *
 * Accepts forward-slash separated paths; strips leading "./" and "/",
 * collapses duplicate slashes, and rejects traversal segments, control
 * characters, and empty/oversized results.
 *
 * $p_allow_root permits the empty path, which denotes the repository root.
 * It is opt-in because every document path is a file path: only a source
 * release record (doc/git/SOURCE_REPOSITORIES.md) may be rooted at the repo.
 *
 * @param string $p_path
 * @param bool   $p_allow_root  Accept '' as the repository root.
 * @return string|false  Canonical path, or false when invalid.
 */
function file_dwg_git_path_sanitize( string $p_path, bool $p_allow_root = false ) {
	$t_path = str_replace( '\\', '/', trim( $p_path ) );
	$t_path = preg_replace( '#/+#', '/', $t_path );
	$t_path = ltrim( $t_path, '/' );
	while( strpos( $t_path, './' ) === 0 ) {
		$t_path = substr( $t_path, 2 );
	}
	if( $t_path === '' ) {
		return $p_allow_root ? '' : false;
	}
	if( substr( $t_path, -1 ) === '/' || strlen( $t_path ) > 1024 ) {
		return false;
	}
	if( preg_match( '/[\x00-\x1f\x7f]/', $t_path ) ) {
		return false;
	}
	foreach( explode( '/', $t_path ) as $t_segment ) {
		if( $t_segment === '' || $t_segment === '.' || $t_segment === '..' ) {
			return false;
		}
	}
	return $t_path;
}

# ── Source repository release records ────────────────────────────────────────
# A primary document whose git_path names a TREE rather than a blob records a
# *release of a repository* — the repository (git_path '') or one subtree of it
# (git_path 'firmware/esc') at a commit — instead of a single file.  The
# document's status workflow is then the release approval, and promoting the
# Draft to On Record is cutting a release.  Design and rationale:
# doc/git/SOURCE_REPOSITORIES.md.
#
# A source record is {dwg}.kind = DWG_KIND_SOURCE, set by
# file_dwg_primary_register() from the object it registers, so the kind can
# never disagree with what is stored.  {dwg}.frozen then says whether it is a
# *release*, pinned at its commit, or a *line*, which follows its branch's tip
# and offers each new commit as a Draft.  file_type still carries
# DWG_TREE_MIME_TYPE for display and Content-Type, but nothing branches on it.
# filesize is forced to 0: a tree object's own size is not the size of
# anything a user would recognise.

/**
 * Whether source release records may be registered in a project.  Off unless
 * $g_dwg_source_release_enabled is ON, and per-project overridable so that
 * only the projects holding source repositories gain the capability.
 *
 * @param int $p_project_id
 * @return bool
 */
function file_dwg_source_release_enabled( int $p_project_id ): bool {
	return ON == config_get( 'dwg_source_release_enabled', OFF, null, $p_project_id );
}

/**
 * Whether a {dwg_primary_file} / {dwg_primary_draft} row records a git tree
 * (a source repository release or line) rather than a single file.
 *
 * Answered from the owning document's kind, which is the single source of
 * truth; the row's file_type is descriptive only.
 *
 * @param array|null $p_row
 * @return bool
 */
function file_dwg_primary_is_tree( $p_row ): bool {
	return is_array( $p_row ) && isset( $p_row['dwg_id'] ) && dwg_is_source( (int)$p_row['dwg_id'] );
}

/**
 * The git tree-ish naming a document's content at a commit.  The repository
 * root is "<sha>:", which git resolves to the root tree; anything else is
 * "<sha>:<path>".
 *
 * @param string $p_sha
 * @param string $p_git_path
 * @return string
 */
function file_dwg_git_tree_ish( string $p_sha, string $p_git_path ): string {
	return $p_sha . ':' . $p_git_path;
}

/**
 * Git's object type at <sha>:<path> — 'blob', 'tree', or '' when absent.
 *
 * @param string $p_bare
 * @param string $p_sha
 * @param string $p_git_path  '' for the repository root.
 * @return string
 */
function file_dwg_git_object_type( string $p_bare, string $p_sha, string $p_git_path ): string {
	$t_type = trim( (string)shell_exec(
		'git --git-dir=' . escapeshellarg( $p_bare ) . ' cat-file -t '
		. escapeshellarg( file_dwg_git_tree_ish( $p_sha, $p_git_path ) ) . ' 2>/dev/null'
	) );
	return ( $t_type === 'blob' || $t_type === 'tree' ) ? $t_type : '';
}

/**
 * The display name of a tree-rooted document: the subtree's basename, or the
 * repository's slug when the document is rooted at the repository itself.
 * Used for the panel label and as the archive's filename stem.
 *
 * @param int    $p_project_id
 * @param string $p_git_path
 * @return string
 */
function file_dwg_tree_display_name( int $p_project_id, string $p_git_path ): string {
	if( $p_git_path !== '' ) {
		return basename( $p_git_path );
	}
	$t_repo_id = repository_id_for_project( $p_project_id );
	$t_repo    = $t_repo_id > 0 ? repository_get_row( $t_repo_id ) : null;
	$t_slug    = $t_repo ? (string)$t_repo['slug'] : '';
	return $t_slug !== '' ? $t_slug : 'repository';
}

/**
 * The archive formats a source release may be downloaded in, mapped to the
 * `git archive --format` name, the filename extension and the MIME type.
 *
 * @return array<string, array{format: string, extension: string, mime: string}>
 */
function file_dwg_source_release_formats(): array {
	return array(
		'zip' => array(
			'format'    => 'zip',
			'extension' => 'zip',
			'mime'      => 'application/zip',
		),
		'tar.gz' => array(
			'format'    => 'tar.gz',
			'extension' => 'tar.gz',
			'mime'      => 'application/gzip',
		),
	);
}

/**
 * Stream a source release to the browser as a git archive of the recorded
 * tree, generated on the fly — nothing is written to disk and nothing is
 * buffered in PHP memory, so a repository of any size downloads in constant
 * memory.  Headers are emitted here; the caller must have cleared output
 * buffering already and must exit afterwards.
 *
 * Content-Length is deliberately absent: git produces the archive as it
 * streams, so the length is not known until it is finished.
 *
 * @param array  $p_row     The {dwg_primary_file}/{dwg_primary_draft} row.
 * @param int    $p_project_id
 * @param string $p_sha     Commit to archive (the row's SHA, or a Draft's).
 * @param string $p_format  Key of file_dwg_source_release_formats().
 * @return bool  false when the repository or commit cannot be read.
 */
function file_dwg_source_release_stream( array $p_row, int $p_project_id, string $p_sha, string $p_format = 'zip' ): bool {
	$t_formats = file_dwg_source_release_formats();
	if( !isset( $t_formats[$p_format] ) ) {
		$p_format = 'zip';
	}
	$t_format = $t_formats[$p_format];

	$t_bare = dwg_project_bare_repo_path( $p_project_id );
	if( $t_bare === '' || !is_dir( $t_bare ) ) {
		return false;
	}
	if( !preg_match( '/^[0-9a-f]{40}$/', $p_sha ) ) {
		return false;
	}
	$t_git_path = (string)$p_row['git_path'];
	if( file_dwg_git_object_type( $t_bare, $p_sha, $t_git_path ) !== 'tree' ) {
		return false;
	}

	# Both the archive's top-level directory and its filename carry the short
	# SHA, so an unpacked release is self-identifying on disk.
	$t_stem   = file_dwg_tree_display_name( $p_project_id, $t_git_path ) . '-' . substr( $p_sha, 0, 8 );
	$t_prefix = $t_stem . '/';

	header( 'Content-Type: ' . $t_format['mime'] );
	http_content_disposition_header( $t_stem . '.' . $t_format['extension'] );
	header( 'X-Content-Type-Options: nosniff' );

	$t_command = 'git --git-dir=' . escapeshellarg( $t_bare )
		. ' archive --format=' . escapeshellarg( $t_format['format'] )
		. ' --prefix=' . escapeshellarg( $t_prefix )
		. ' ' . escapeshellarg( file_dwg_git_tree_ish( $p_sha, $t_git_path ) );

	passthru( $t_command . ' 2>/dev/null' );
	return true;
}

/**
 * Build the repo-relative path for a NEW primary document from the
 * per-project path template ($g_dwg_repo_path_template).
 *
 * Supported tokens: {dwg_id}, {filename}, {category}.  The default template
 * "{dwg_id}/{filename}" is collision-free by construction; templates such as
 * "{category}/{filename}" produce human-legible repositories at the cost of
 * a creation-time collision check (file_dwg_primary_path_in_use()).
 *
 * Existing documents keep their registered directory on replacement — this
 * builder is consulted only when no path is registered yet.
 *
 * @param int    $p_dwg_id
 * @param string $p_filename
 * @return string  Sanitised repo-relative path.
 * @throws ClientException when the template produces an invalid path.
 */
function file_dwg_primary_build_path( int $p_dwg_id, string $p_filename, int $p_project_id = 0 ): string {
	$t_project_id = $p_project_id > 0 ? $p_project_id : (int)dwg_get_field( $p_dwg_id, 'project_id' );
	$t_template   = (string)config_get( 'dwg_repo_path_template', '{dwg_id}/{filename}', null, $t_project_id );

	$t_category = '';
	if( strpos( $t_template, '{category}' ) !== false ) {
		$t_category_id = (int)dwg_get_field( $p_dwg_id, 'category_id' );
		$t_category    = $t_category_id > 0 ? (string)category_get_name( $t_category_id ) : '';
		if( $t_category === '' ) {
			$t_category = 'general';
		}
	}

	$t_path = strtr( $t_template, array(
		'{dwg_id}'   => (string)$p_dwg_id,
		'{filename}' => $p_filename,
		'{category}' => $t_category,
	) );

	$t_path = file_dwg_git_path_sanitize( $t_path );
	if( $t_path === false ) {
		throw new ClientException(
			'Invalid document path from template for dwg ' . $p_dwg_id,
			ERROR_INVALID_FIELD_VALUE, array( 'git_path' )
		);
	}
	return $t_path;
}

/**
 * Whether a repo-relative path is already registered by another document in
 * any project sharing the same repository.
 *
 * The check exists because a file document's path is a *write* target:
 * GitFileStorageBackend::store() commits the uploaded file there, so two
 * documents claiming one path would overwrite each other.  A source release
 * never writes — it registers an existing commit by reference — so tree rows
 * are excluded from the search, and registering one skips the check
 * altogether.  Several documents may therefore record the same tree, which is
 * what successive releases of one component are, and what two release lines
 * of one subtree are.  See doc/git/SOURCE_REPOSITORIES.md.
 *
 * @param int    $p_dwg_id      Document being registered (excluded from the check).
 * @param int    $p_project_id  Project the document belongs to.
 * @param string $p_git_path
 * @return int  The dwg_id currently holding the path, or 0 when free.
 */
function file_dwg_primary_path_in_use( int $p_dwg_id, int $p_project_id, string $p_git_path ): int {
	$t_repo_id = repository_id_for_project( $p_project_id );
	if( $t_repo_id === 0 ) {
		return 0;
	}
	$t_project_ids = repository_project_ids( $t_repo_id );
	if( empty( $t_project_ids ) ) {
		return 0;
	}

	db_param_push();
	$t_params = array( $p_git_path, $p_dwg_id );
	$t_in     = array();
	foreach( $t_project_ids as $t_id ) {
		$t_in[]     = db_param();
		$t_params[] = (int)$t_id;
	}
	$t_result = db_query(
		'SELECT f.dwg_id FROM {dwg_primary_file} f'
		. ' INNER JOIN {dwg} d ON d.id = f.dwg_id'
		. ' WHERE f.git_path=' . db_param() . ' AND f.dwg_id<>' . db_param()
		. ' AND d.kind<>' . DWG_KIND_SOURCE
		. ' AND d.project_id IN (' . implode( ',', $t_in ) . ')',
		$t_params, 1
	);
	$t_holder = db_result( $t_result );
	if( $t_holder !== false ) {
		return (int)$t_holder;
	}
	db_param_push();
	$t_params = array( $p_git_path, $p_dwg_id );
	$t_in = array();
	foreach( $t_project_ids as $t_id ) {
		$t_in[] = db_param();
		$t_params[] = (int)$t_id;
	}
	$t_result = db_query(
		'SELECT f.dwg_id FROM {dwg_primary_draft} f'
		. ' INNER JOIN {dwg} d ON d.id = f.dwg_id'
		. ' WHERE f.git_path=' . db_param() . ' AND f.dwg_id<>' . db_param()
		. ' AND d.kind<>' . DWG_KIND_SOURCE
		. ' AND d.project_id IN (' . implode( ',', $t_in ) . ')',
		$t_params, 1
	);
	$t_holder = db_result( $t_result );
	return $t_holder === false ? 0 : (int)$t_holder;
}

/**
 * Register an existing commit as a document's primary file — by reference,
 * without performing any git write.  This is the single choke point through
 * which every primary-file registration flows (uploads register the commit
 * they just created; the repository importer registers pre-existing content).
 *
 * Verifies that the blob exists at <sha>:<git_path> in the project's bare
 * repository, enforces per-repository path uniqueness, and inserts/replaces
 * the {dwg_primary_file} row.  Every registration records the SHA in
 * documents.reference.  With $p_pin (default), the SHA is also pinned as a
 * permanent refs/doctis/approved/* ref; importers can defer approval.
 *
 * @param int    $p_dwg_id
 * @param int    $p_user_id     Doctis user performing the registration.
 * @param string $p_git_path    Repo-relative path of the file.
 * @param string $p_sha         Full 40-char commit SHA; '' registers HEAD.
 * @param string $p_description Optional revision note.
 * @param bool   $p_pin         Pin an approved ref; independent of the reference.
 * @param string $p_file_type   MIME type; '' derives from the file extension.
 * @param array  $p_options     'allow_tree' => bool, accept a git tree and so
 *                              record a source repository rather than a file;
 *                              'frozen' => bool, pin it as a *release* rather
 *                              than a *line* that follows its branch;
 *                              'branch' => string, the line to record instead
 *                              of whatever the repository's HEAD names; when
 *                              the branch exists, the commit must be in its
 *                              history.
 * @return array{git_sha: string, git_path: string, filename: string, filesize: int}
 * @throws ClientException when the SHA/path do not exist or the path collides.
 * @throws ServiceException when the project has no repository on disk.
 */
function file_dwg_primary_register( int $p_dwg_id, int $p_user_id, string $p_git_path, string $p_sha = '', string $p_description = '', bool $p_pin = true, string $p_file_type = '', array $p_options = array() ): array {
	return repository_association_with_lock( static fn() => file_dwg_primary_register_locked( $p_dwg_id, $p_user_id, $p_git_path, $p_sha, $p_description, $p_pin, $p_file_type, $p_options ) );
}

/** @internal Called with the repository association lock held. */
function file_dwg_primary_register_locked( int $p_dwg_id, int $p_user_id, string $p_git_path, string $p_sha = '', string $p_description = '', bool $p_pin = true, string $p_file_type = '', array $p_options = array() ): array {
	$t_project_id = (int)dwg_get_field( $p_dwg_id, 'project_id' );
	$t_previous = file_dwg_primary_get( $p_dwg_id );

	# A re-registration of a source release (promotion, re-pin) keeps its
	# nature and its release line without the caller having to restate them.
	$t_allow_tree = !empty( $p_options['allow_tree'] ) || file_dwg_primary_is_tree( $t_previous );
	$t_want_branch = (string)( $p_options['branch'] ?? '' );
	if( $t_want_branch === '' && $t_previous ) {
		$t_want_branch = (string)$t_previous['git_branch'];
	}

	$t_git_path = file_dwg_git_path_sanitize( $p_git_path, $t_allow_tree );
	if( $t_git_path === false ) {
		throw new ClientException(
			'Invalid document path: ' . $p_git_path,
			ERROR_INVALID_FIELD_VALUE, array( 'git_path' )
		);
	}

	$t_bare = dwg_project_bare_repo_path( $t_project_id );
	if( $t_bare === '' || !is_dir( $t_bare ) ) {
		throw new ServiceException(
			'Project ' . $t_project_id . ' has no repository on disk',
			ERROR_GENERIC
		);
	}

	$t_sha = strtolower( trim( $p_sha ) );
	if( $t_sha === '' ) {
		$t_sha = trim( (string)shell_exec(
			'git --git-dir=' . escapeshellarg( $t_bare ) . ' rev-parse HEAD 2>/dev/null'
		) );
	}
	if( !preg_match( '/^[0-9a-f]{40}$/', $t_sha ) ) {
		throw new ClientException(
			'Cannot resolve commit SHA for registration',
			ERROR_INVALID_FIELD_VALUE, array( 'sha' )
		);
	}

	# cat-file succeeds for trees as well as blobs, so the type decides what
	# kind of record this is rather than being assumed from the path.
	$t_object_type = file_dwg_git_object_type( $t_bare, $t_sha, $t_git_path );
	if( $t_object_type === '' ) {
		throw new ClientException(
			'Path "' . $t_git_path . '" does not exist at commit ' . substr( $t_sha, 0, 8 ),
			ERROR_INVALID_FIELD_VALUE, array( 'git_path' )
		);
	}
	if( $t_object_type === 'tree' && !$t_allow_tree ) {
		throw new ClientException(
			'Path "' . $t_git_path . '" is a directory; only a source release record may be '
				. 'rooted at one (see doc/git/SOURCE_REPOSITORIES.md)',
			ERROR_INVALID_FIELD_VALUE, array( 'git_path' )
		);
	}

	$t_holder = $t_object_type === 'tree'
		? 0 : file_dwg_primary_path_in_use( $p_dwg_id, $t_project_id, $t_git_path );
	if( $t_holder !== 0 ) {
		throw new ClientException(
			'Path "' . $t_git_path . '" is already registered to document ' . $t_holder,
			ERROR_INVALID_FIELD_VALUE, array( 'git_path' )
		);
	}

	if( $t_object_type === 'tree' ) {
		# A tree object's own size describes the directory listing, not the
		# content, and there is no MIME type for "a repository at a commit".
		$t_filesize = 0;
	} else {
		$t_size_str = trim( (string)shell_exec(
			'git --git-dir=' . escapeshellarg( $t_bare ) .
			' cat-file -s ' . escapeshellarg( $t_sha . ':' . $t_git_path ) . ' 2>/dev/null'
		) );
		$t_filesize = is_numeric( $t_size_str ) ? (int)$t_size_str : 0;

		# A git-LFS pointer's own size is a couple of hundred bytes of text
		# describing the file.  The size that means anything to a reader --
		# shown in the document panel, in Git Store and in the API -- is the
		# file's, which the pointer states.  Small enough to read whole,
		# because the pointer check rejects anything that is not.
		if( $t_filesize > 0 && $t_filesize <= 1024 ) {
			$t_pointer = git_lfs_parse_pointer( (string)shell_exec(
				'git --git-dir=' . escapeshellarg( $t_bare ) .
				' cat-file blob ' . escapeshellarg( $t_sha . ':' . $t_git_path ) . ' 2>/dev/null'
			) );
			if( $t_pointer !== null ) {
				$t_filesize = $t_pointer['size'];
			}
		}
	}

	# Record the release line the caller named, when it still exists; two
	# documents may track two branches of one repository.
	$t_branch = '';
	if( $t_want_branch !== '' && file_dwg_git_branch_exists( $t_bare, $t_want_branch ) ) {
		$t_branch = $t_want_branch;

		# A caller that names the branch is recording provenance: "this is
		# the <branch> line, at this commit".  A commit outside that branch's
		# history would make the record untrue, so refuse it.  Only explicit
		# requests are checked -- a re-registration that merely inherits the
		# previous row's branch (an upload, a move) is not claiming one.
		if( !empty( $p_options['branch'] )
			&& !file_dwg_git_commit_on_branch( $t_bare, $t_sha, $t_branch ) ) {
			throw new ClientException(
				sprintf( lang_get( 'dwg_cut_release_off_branch' ), substr( $t_sha, 0, 8 ), $t_branch ),
				ERROR_INVALID_FIELD_VALUE, array( 'sha' ) );
		}
	}
	if( $t_branch === '' ) {
		$t_branch = trim( (string)shell_exec(
			'git --git-dir=' . escapeshellarg( $t_bare ) . ' symbolic-ref --short HEAD 2>/dev/null'
		) );
	}
	if( $t_branch === '' ) {
		$t_branch = 'main';
	}

	if( $t_object_type === 'tree' ) {
		$t_filename  = file_dwg_tree_display_name( $t_project_id, $t_git_path );
		$t_file_type = DWG_TREE_MIME_TYPE;
	} else {
		$t_filename  = basename( $t_git_path );
		$t_file_type = $p_file_type !== '' ? $p_file_type
			: ( file_dwg_get_content_type_override( $t_filename ) ?: 'application/octet-stream' );
	}

	repository_association_use_storage( $t_project_id );

	db_param_push();
	db_query( 'DELETE FROM {dwg_primary_file} WHERE dwg_id=' . db_param(), array( $p_dwg_id ) );
	db_param_push();
	db_query(
		'INSERT INTO {dwg_primary_file}
		( dwg_id, user_id, filename, filesize, file_type, git_sha, git_path, date_added, description, git_branch )
		VALUES
		( ' . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ',
		  ' . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ' )',
		array(
			$p_dwg_id,
			$p_user_id,
			$t_filename,
			$t_filesize,
			$t_file_type,
			$t_sha,
			$t_git_path,
			db_now(),
			$p_description,
			$t_branch,
		)
	);

	# The kind follows the object actually registered, so the two cannot drift.
	# Freezing is the caller's to state, and a re-registration keeps it.
	dwg_set_kind( $p_dwg_id, $t_object_type === 'tree' ? DWG_KIND_SOURCE : DWG_KIND_DOCUMENT );
	dwg_set_frozen( $p_dwg_id,
		$p_options['frozen'] ?? ( $t_previous ? dwg_is_frozen( $p_dwg_id ) : false ) );

	# A document registered from Git has a reference regardless of approval.
	file_dwg_set_document_reference( $p_dwg_id, $t_sha );
	if( $p_pin ) {
		file_dwg_git_pin_approved( $p_dwg_id, $t_sha );
	}

	history_dwg_log_event_direct(
		$p_dwg_id, 'primary_document',
		file_dwg_primary_history_value( $t_previous ),
		file_dwg_primary_history_value( array( 'git_sha' => $t_sha, 'filename' => $t_filename ) ),
		$p_user_id
	);

	return array(
		'git_sha'  => $t_sha,
		'git_path' => $t_git_path,
		'filename' => $t_filename,
		'filesize' => $t_filesize,
	);

}

/** Stage a replacement without changing the On Record file or reference. */
function file_dwg_primary_draft_register( int $p_dwg_id, int $p_user_id, string $p_git_path, string $p_sha, string $p_description = '', string $p_file_type = '' ): array {
	return repository_association_with_lock( static fn() => file_dwg_primary_draft_register_locked( $p_dwg_id, $p_user_id, $p_git_path, $p_sha, $p_description, $p_file_type ) );
}

/** @internal Called with the repository association lock held. */
function file_dwg_primary_draft_register_locked( int $p_dwg_id, int $p_user_id, string $p_git_path, string $p_sha, string $p_description = '', string $p_file_type = '' ): array {
	$t_previous = file_dwg_primary_draft_get( $p_dwg_id );
	$t_project_id = (int)dwg_get_field( $p_dwg_id, 'project_id' );
	$t_bare = dwg_project_bare_repo_path( $t_project_id );
	# A source release's Draft is a tree like its On Record version.
	$t_allow_tree = file_dwg_primary_is_tree( $t_previous )
		|| file_dwg_primary_is_tree( file_dwg_primary_get( $p_dwg_id ) );
	$t_git_path = file_dwg_git_path_sanitize( $p_git_path, $t_allow_tree );
	$t_sha = strtolower( trim( $p_sha ) );
	if( $t_sha === '' ) {
		$t_sha = trim( (string)shell_exec( 'git --git-dir=' . escapeshellarg( $t_bare ) . ' rev-parse HEAD 2>/dev/null' ) );
	}
	if( $t_git_path === false || !preg_match( '/^[0-9a-f]{40}$/', $t_sha ) ) {
		throw new ClientException( 'Invalid draft path or commit', ERROR_INVALID_FIELD_VALUE, array( 'git_path' ) );
	}
	$t_holder = $t_allow_tree ? 0 : file_dwg_primary_path_in_use( $p_dwg_id, $t_project_id, $t_git_path );
	if( $t_holder !== 0 ) {
		throw new ClientException( 'Draft path is registered to document ' . $t_holder, ERROR_INVALID_FIELD_VALUE, array( 'git_path' ) );
	}
	$t_object_type = file_dwg_git_object_type( $t_bare, $t_sha, $t_git_path );
	if( $t_object_type === '' || ( $t_object_type === 'tree' && !$t_allow_tree ) ) {
		throw new ClientException( 'Draft file is absent at commit', ERROR_INVALID_FIELD_VALUE, array( 'git_path' ) );
	}
	if( $t_object_type === 'tree' ) {
		$t_size_str = '0';
	} else {
		$t_size_str = trim( (string)shell_exec( 'git --git-dir=' . escapeshellarg( $t_bare )
			. ' cat-file -s ' . escapeshellarg( $t_sha . ':' . $t_git_path ) . ' 2>/dev/null' ) );
		if( !ctype_digit( $t_size_str ) ) {
			throw new ClientException( 'Draft file is absent at commit', ERROR_INVALID_FIELD_VALUE, array( 'git_path' ) );
		}
	}
	$t_branch = trim( (string)shell_exec( 'git --git-dir=' . escapeshellarg( $t_bare ) . ' symbolic-ref --short HEAD 2>/dev/null' ) );
	$t_branch = $t_branch !== '' ? $t_branch : 'main';
	if( $t_object_type === 'tree' ) {
		$t_filename  = file_dwg_tree_display_name( $t_project_id, $t_git_path );
		$t_file_type = DWG_TREE_MIME_TYPE;
	} else {
		$t_filename = basename( $t_git_path );
		$t_file_type = $p_file_type !== '' ? $p_file_type : ( file_dwg_get_content_type_override( $t_filename ) ?: 'application/octet-stream' );
	}
	repository_association_use_storage( $t_project_id );

	db_param_push();
	db_query( 'DELETE FROM {dwg_primary_draft} WHERE dwg_id=' . db_param(), array( $p_dwg_id ) );
	db_param_push();
	db_query(
		'INSERT INTO {dwg_primary_draft}
		( dwg_id, user_id, filename, filesize, file_type, git_sha, git_path, date_added, description, git_branch )
		VALUES
		( ' . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ',
		  ' . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ' )',
		array( $p_dwg_id, $p_user_id, $t_filename, (int)$t_size_str, $t_file_type,
			$t_sha, $t_git_path, db_now(), $p_description, $t_branch )
	);
	history_dwg_log_event_direct( $p_dwg_id, 'primary_document_draft',
		file_dwg_primary_history_value( $t_previous ),
		file_dwg_primary_history_value( array( 'git_sha' => $t_sha, 'filename' => $t_filename ) ), $p_user_id );
	return array( 'git_sha' => $t_sha, 'git_path' => $t_git_path,
		'filename' => $t_filename, 'filesize' => (int)$t_size_str );

}

/**
 * Store a primary document file for a dwg: commit it into the project
 * repository via the GIT backend. First uploads register On Record;
 * replacements are staged as Draft until a manager promotes them.
 *
 * The document's location in the repository is sticky: a replacement keeps
 * the registered directory (only the basename may change); the path template
 * is consulted only for a document with no registered path yet.
 *
 * @param int    $p_dwg_id
 * @param int    $p_user_id
 * @param string $p_tmp_file      Path to the uploaded temp file
 * @param string $p_filename      Original filename from the browser
 * @param int    $p_filesize      File size in bytes
 * @param string $p_file_type     MIME type
 * @param string $p_description   Optional revision note
 * @param string $p_git_path      Optional repo-relative path for a document
 *                                with no registered path yet (overrides the
 *                                path template; ignored for replacements)
 * @return array{git_sha: string, git_path: string, filename: string, filesize: int}
 */
function file_dwg_primary_add( $p_dwg_id, $p_user_id, $p_tmp_file, $p_filename, $p_filesize, $p_file_type, $p_description = '', $p_git_path = '' ) {
	return repository_association_with_lock( static fn() => file_dwg_primary_add_locked( $p_dwg_id, $p_user_id, $p_tmp_file, $p_filename, $p_filesize, $p_file_type, $p_description, $p_git_path ) );
}

/** @internal Called with the repository association lock held. */
function file_dwg_primary_add_locked( $p_dwg_id, $p_user_id, $p_tmp_file, $p_filename, $p_filesize, $p_file_type, $p_description = '', $p_git_path = '' ) {
	$t_project_id = (int)dwg_get_field( $p_dwg_id, 'project_id' );
	$t_backend    = file_dwg_get_storage_backend();

	$t_on_record = file_dwg_primary_get( $p_dwg_id );
	$t_existing = file_dwg_primary_draft_get( $p_dwg_id ) ?: $t_on_record;

	# A source release records a repository at a commit; its content arrives by
	# git push, never by a browser upload that would commit one stray file.
	if( file_dwg_primary_is_tree( $t_existing ) ) {
		throw new ClientException(
			'Document ' . (int)$p_dwg_id . ' is a source release record; its content is '
				. 'changed by pushing to the repository, not by uploading a file',
			ERROR_INVALID_FIELD_VALUE, array( 'primary_document_file' )
		);
	}

	if( $t_existing && $t_existing['git_path'] !== '' ) {
		# Replacement: keep the registered directory, adopt the new basename.
		$t_dir      = dirname( $t_existing['git_path'] );
		$t_git_path = ( $t_dir === '.' ? '' : $t_dir . '/' ) . $p_filename;
		$t_git_path = file_dwg_git_path_sanitize( $t_git_path );
		if( $t_git_path === false ) {
			throw new ClientException(
				'Invalid document filename: ' . $p_filename,
				ERROR_INVALID_FIELD_VALUE, array( 'filename' )
			);
		}
	} else if( $p_git_path !== '' ) {
		$t_git_path = file_dwg_git_path_sanitize( $p_git_path );
		if( $t_git_path === false ) {
			throw new ClientException(
				'Invalid document path: ' . $p_git_path,
				ERROR_INVALID_FIELD_VALUE, array( 'git_path' )
			);
		}
	} else {
		$t_git_path = file_dwg_primary_build_path( (int)$p_dwg_id, $p_filename );
	}

	repository_id_for_project_or_create( $t_project_id );

	# Fail before touching git when the path is taken by another document.
	$t_holder = file_dwg_primary_path_in_use( (int)$p_dwg_id, $t_project_id, $t_git_path );
	if( $t_holder !== 0 ) {
		throw new ClientException(
			'Path "' . $t_git_path . '" is already registered to document ' . $t_holder,
			ERROR_INVALID_FIELD_VALUE, array( 'git_path' )
		);
	}

	$t_metadata = array(
		'dwg_id'     => $p_dwg_id,
		'project_id' => $t_project_id,
		'filename'   => $p_filename,
		'git_path'   => $t_git_path,
		'user_id'    => $p_user_id,
	);

	# browser_upload=false: the temp file was written programmatically (not via
	# an HTTP multipart upload), so copy() must be used instead of move_uploaded_file().
	$t_stored  = $t_backend->store(
		$p_tmp_file, $p_filesize, $p_filename, $t_git_path, false, $t_metadata
	);
	$t_git_sha = $t_stored['diskfile'];

	# Replacement that changed the path: soft-delete the file at the OLD path
	# so HEAD holds exactly one copy.  When the path is unchanged, the store
	# commit already replaced the content in place — deleting here would strip
	# the file we just stored from HEAD.
	if( $t_existing && $t_existing['git_path'] !== '' && $t_existing['git_path'] !== $t_git_path ) {
		$t_backend->delete( $t_existing['git_sha'], $t_project_id, array(
			'dwg_id'     => $p_dwg_id,
			'project_id' => $t_project_id,
			'filename'   => $t_existing['filename'],
			'git_path'   => $t_existing['git_path'],
			'user_id'    => $p_user_id,
		) );
		# The deletion creates a second commit. Stage the final HEAD SHA.
		$t_git_sha = '';
	}

	if( $t_on_record ) {
		return file_dwg_primary_draft_register(
			(int)$p_dwg_id, (int)$p_user_id, $t_git_path, $t_git_sha, $p_description, $p_file_type
		);
	}
	return file_dwg_primary_register(
		(int)$p_dwg_id, (int)$p_user_id, $t_git_path, $t_git_sha, $p_description,
		/* pin */ true, $p_file_type
	);

}

/**
 * Update the reference field in the {documents} table for the given dwg.
 * The reference lives in {documents} (joined via {dwg}.document_id), not
 * in {dwg} itself, so dwg_set_field() cannot be used.
 *
 * @param int    $p_dwg_id   Document tracker row id ({dwg}.id)
 * @param string $p_reference New reference value
 * @return void
 */
function file_dwg_set_document_reference( int $p_dwg_id, string $p_reference ): void {
	db_param_push();
	$t_query = 'UPDATE {documents} d'
		. ' INNER JOIN {dwg} w ON w.document_id = d.id'
		. ' SET d.reference = ' . db_param()
		. ' WHERE w.id = ' . db_param();
	db_query( $t_query, array( $p_reference, $p_dwg_id ) );
	# Later reads in the same request must see the new reference.
	dwg_clear_cache( $p_dwg_id );
}

/**
 * Delete the primary document file for a dwg from both the storage backend
 * and the {dwg_primary_file} table.
 *
 * @param int $p_dwg_id
 * @return void
 */
function file_dwg_primary_delete( $p_dwg_id ) {
	$t_row = file_dwg_primary_get( $p_dwg_id );
	$t_draft = file_dwg_primary_draft_get( $p_dwg_id );
	if( !$t_row ) {
		db_param_push();
		db_query( 'DELETE FROM {dwg_primary_draft} WHERE dwg_id=' . db_param(), array( (int)$p_dwg_id ) );
		return;
	}

	$t_project_id = dwg_get_field( $p_dwg_id, 'project_id' );
	$t_backend    = file_dwg_get_storage_backend();
	$t_delete_row = $t_draft ?: $t_row;
	$t_metadata   = array(
		'dwg_id'     => $p_dwg_id,
		'project_id' => $t_project_id,
		'filename'   => $t_delete_row['filename'],
		'git_path'   => $t_delete_row['git_path'],
		'user_id'    => $t_delete_row['user_id'],
	);

	$t_backend->delete( $t_delete_row['git_sha'], $t_project_id, $t_metadata );

	db_param_push();
	db_query( 'DELETE FROM {dwg_primary_draft} WHERE dwg_id=' . db_param(), array( (int)$p_dwg_id ) );
	db_param_push();
	db_query( 'DELETE FROM {dwg_primary_file} WHERE dwg_id=' . db_param(), array( (int)$p_dwg_id ) );
}

/**
 * First half of moving a document's primary file with the document
 * (dwg_move()), run before the project changes.  When the target project
 * resolves to a different repository, the On Record file is committed into
 * that repository, so a failure leaves the document where it was.
 *
 * The file keeps its repository path unless that path is registered to
 * another document in the target repository or already exists at its HEAD;
 * then the target project's path template is used.  Only the On Record
 * version is carried: its earlier history stays in the source repository.
 * A document with a Draft (a staged upload or an unpromoted Git edit) is
 * refused; promote or discard the Draft first.
 *
 * @param int $p_dwg_id
 * @param int $p_target_project_id
 * @param int $p_user_id           Acting user (git author).
 * @return array|null What file_dwg_primary_move_complete() needs, or null
 *                    when nothing has to move.
 * @throws ClientException when the document cannot be moved.
 */
function file_dwg_primary_move_prepare( int $p_dwg_id, int $p_target_project_id, int $p_user_id ): ?array {
	$t_row = file_dwg_primary_get( $p_dwg_id );
	# A source release names a tree in one specific repository; copying it into
	# another is not a file move, and a repo-rooted path would silently resolve
	# against the target repository's own root.
	if( !$t_row || $t_row['git_path'] === '' || file_dwg_primary_is_tree( $t_row ) ) {
		return null;
	}
	$t_source_project_id = (int)dwg_get_field( $p_dwg_id, 'project_id' );
	$t_source_repo = repository_id_for_project( $t_source_project_id );
	$t_target_repo = repository_id_for_project( $p_target_project_id );
	if( $t_source_repo === 0 || $t_source_repo === $t_target_repo ) {
		return null;   # same repository (or none to move from): the path stays valid
	}

	$t_head = file_dwg_git_head_info( $p_dwg_id );
	if( file_dwg_primary_draft_get( $p_dwg_id ) || ( $t_head && $t_head['has_draft'] ) ) {
		throw new ClientException(
			'Document ' . $p_dwg_id . ' has a Draft; promote or discard it before moving the document to another repository',
			ERROR_INVALID_FIELD_VALUE, array( 'draft' )
		);
	}

	$t_backend = file_dwg_get_storage_backend();
	$t_content = $t_backend->retrieve( $t_row, $t_source_project_id );
	if( $t_content === false ) {
		throw new ClientException(
			'The On Record file of document ' . $p_dwg_id . ' could not be read from its repository',
			ERROR_INVALID_FIELD_VALUE, array( 'git_path' )
		);
	}

	# Keep the path when it is free in the target repository.
	$t_target_bare = $t_target_repo > 0 ? repository_bare_path( $t_target_repo ) : '';
	$t_path_free = function( string $p_path ) use ( $p_dwg_id, $p_target_project_id, $t_target_bare ): bool {
		if( file_dwg_primary_path_in_use( $p_dwg_id, $p_target_project_id, $p_path ) !== 0 ) {
			return false;
		}
		return $t_target_bare === '' || !is_dir( $t_target_bare )
			|| file_dwg_git_object_sha( $t_target_bare, 'HEAD', $p_path ) === null;
	};
	$t_git_path = $t_row['git_path'];
	if( !$t_path_free( $t_git_path ) ) {
		$t_git_path = file_dwg_primary_build_path( $p_dwg_id, $t_row['filename'], $p_target_project_id );
		if( !$t_path_free( $t_git_path ) ) {
			throw new ClientException(
				'Neither "' . $t_row['git_path'] . '" nor "' . $t_git_path . '" is free in the target repository',
				ERROR_INVALID_FIELD_VALUE, array( 'git_path' )
			);
		}
	}

	$t_tmp = tempnam( sys_get_temp_dir(), 'doctis-move-' );
	file_put_contents( $t_tmp, $t_content['content'] );
	try {
		# store() resolves (or creates) the repository from the metadata project.
		$t_stored = $t_backend->store( $t_tmp, strlen( $t_content['content'] ), $t_row['filename'], $t_git_path, false, array(
			'dwg_id'     => $p_dwg_id,
			'project_id' => $p_target_project_id,
			'filename'   => basename( $t_git_path ),
			'git_path'   => $t_git_path,
			'user_id'    => $p_user_id,
		) );
	} finally {
		@unlink( $t_tmp );
	}

	return array(
		'source_project_id' => $t_source_project_id,
		'previous'          => $t_row,
		'git_path'          => $t_git_path,
		'git_sha'           => (string)$t_stored['diskfile'],
	);
}

/**
 * Second half of moving a document's primary file, run after dwg_move()
 * changed the project: register the carried file On Record in the target
 * repository (history, Reference and approved pin follow), then remove it
 * from the source repository's HEAD.  The source keeps its history.
 *
 * @param int   $p_dwg_id
 * @param array $p_prepared From file_dwg_primary_move_prepare().
 * @param int   $p_user_id
 * @return void
 */
function file_dwg_primary_move_complete( int $p_dwg_id, array $p_prepared, int $p_user_id ): void {
	$t_previous = $p_prepared['previous'];
	file_dwg_primary_register( $p_dwg_id, $p_user_id, $p_prepared['git_path'], $p_prepared['git_sha'],
		(string)$t_previous['description'], /* pin */ true, (string)$t_previous['file_type'] );

	# Soft-delete the old copy, unless another document in the source
	# repository has registered that path since.
	$t_source_project_id = (int)$p_prepared['source_project_id'];
	$t_source_bare = dwg_project_bare_repo_path( $t_source_project_id );
	if( $t_source_bare !== '' && is_dir( $t_source_bare )
	 && file_dwg_git_object_sha( $t_source_bare, 'HEAD', $t_previous['git_path'] ) !== null
	 && file_dwg_primary_path_in_use( $p_dwg_id, $t_source_project_id, $t_previous['git_path'] ) === 0 ) {
		file_dwg_get_storage_backend()->delete( $t_previous['git_sha'], $t_source_project_id, array(
			'dwg_id'     => $p_dwg_id,
			'project_id' => $t_source_project_id,
			'filename'   => $t_previous['filename'],
			'git_path'   => $t_previous['git_path'],
			'user_id'    => $p_user_id,
		) );
	}
}

/**
 * Retrieve the content of a primary document file for download.
 * Returns array( $type, $content ) matching the pattern used by file_dwg_get_content().
 *
 * @param int $p_dwg_id
 * @return array|false  array( mime_type, content_bytes ) or false on failure
 */
function file_dwg_primary_get_content( $p_dwg_id ) {
	$t_row = file_dwg_primary_get( $p_dwg_id );
	if( !$t_row ) {
		return false;
	}

	$t_project_id = dwg_get_field( $p_dwg_id, 'project_id' );
	$t_backend    = file_dwg_get_storage_backend();

	return $t_backend->retrieve( $t_row, $t_project_id );
}

/**
 * Whether a document is an ordinary file held in a repository under the
 * SOURCE push policy -- registrable and approvable, but not under full
 * document control.
 *
 * Its approved versions are as safe as anywhere: every promotion pins a
 * refs/doctis/approved/* ref, and those refs are unpushable under both
 * policies.  What the source policy gives up is the record AROUND them:
 * force-push and branch deletion are allowed, so the commits between two
 * approved versions can be rewritten, a Draft under review can be replaced,
 * and the branch it follows can be deleted.  ISO 9001 clause 7.5.3 expects
 * that record of changes, so the user is told rather than refused.
 *
 * Source records (a registered repository or subtree) are excluded: living
 * in a source repository is their purpose, not a hazard.
 *
 * @param int $p_dwg_id
 * @return bool
 */
function file_dwg_in_source_repository( int $p_dwg_id ): bool {
	if( dwg_is_source( $p_dwg_id ) ) {
		return false;
	}
	$t_repository_id = repository_id_for_project( (int)dwg_get_field( $p_dwg_id, 'project_id' ) );
	return $t_repository_id > 0
		&& repository_push_policy( $t_repository_id ) === DWG_PUSH_POLICY_SOURCE;
}

/**
 * Send a retrieved primary-document body to the client.
 *
 * Shared by every file_download.php route that serves a registered document,
 * because what a retrieve() returns is not always bytes: a git-LFS-backed
 * document comes back as a path to its object in the LFS store, and must be
 * streamed rather than held in memory -- being too large for a repository is
 * the reason it is in LFS at all.  Emits Content-Length and the sniffing
 * guard; the caller has already sent the type and disposition headers.
 *
 * @param array $p_result  A retrieve() result: 'content', or 'file'.
 * @return void
 */
function file_dwg_send_content( array $p_result ): void {
	if( isset( $p_result['file'] ) ) {
		header( 'Content-Length: ' . filesize( $p_result['file'] ) );
		header( 'X-Content-Type-Options: nosniff' );
		# Nothing may stand between readfile() and the socket, or the whole
		# object is buffered after all.
		while( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		readfile( $p_result['file'] );
		return;
	}

	header( 'Content-Length: ' . strlen( $p_result['content'] ) );
	header( 'X-Content-Type-Options: nosniff' );
	echo $p_result['content'];
}

/**
 * Retrieve the document-specific Draft revision. The historical function name
 * is retained for callers, but a staged upload is read at its recorded commit;
 * a direct Git edit is read at the last commit affecting this file.
 *
 * @param int $p_dwg_id
 * @return array{type: string, content: string}|false
 */
function file_dwg_primary_get_head_content( int $p_dwg_id, string $p_expected_sha = '' ) {
	$t_row = file_dwg_primary_draft_get( $p_dwg_id ) ?: file_dwg_primary_get( $p_dwg_id );
	if( !$t_row ) {
		return false;
	}

	$t_head = file_dwg_git_head_info( $p_dwg_id );
	if( !$t_head || !$t_head['has_draft'] || $t_head['filename'] === null
		|| ( $p_expected_sha !== '' && !hash_equals( $p_expected_sha, $t_head['sha'] ) ) ) {
		return false;
	}

	$t_project_id = dwg_get_field( $p_dwg_id, 'project_id' );
	$t_backend    = file_dwg_get_storage_backend();

	# A staged replacement remains an exact, downloadable revision even if a
	# later direct Git edit makes it unsafe to promote without re-uploading.
	$t_head_row            = $t_row;
	$t_head_row['git_sha'] = $t_head['sha'];

	return $t_backend->retrieve( $t_head_row, $t_project_id );
}

/**
 * Retrieve the content of the primary document file at an arbitrary historical git SHA.
 *
 * Used by file_download.php?type=dwg_primary_at_sha to serve the exact document
 * version that was on record when a specific issue was raised.
 *
 * @param int    $p_dwg_id  Document ID
 * @param string $p_sha     Full 40-character git commit SHA
 * @return array|false  ['type' => mime, 'content' => bytes, 'filename' => name]
 *                      or false if the file or commit cannot be found.
 */
function file_dwg_primary_get_content_at_sha( int $p_dwg_id, string $p_sha ) {
	if( !preg_match( '/^[0-9a-f]{40}$/i', $p_sha ) ) {
		return false;
	}

	$t_row = file_dwg_primary_get( $p_dwg_id );
	if( !$t_row ) {
		return false;
	}

	$t_project_id = dwg_get_field( $p_dwg_id, 'project_id' );
	$t_backend    = file_dwg_get_storage_backend();

	# The registered git_path is the document's identity in the repository;
	# retrieve it at the requested historical commit.  A path that did not
	# exist yet at that commit (e.g. the document was moved later) fails
	# cleanly via retrieve() returning false.
	$t_sha_row            = $t_row;
	$t_sha_row['git_sha'] = $p_sha;

	$t_result = $t_backend->retrieve( $t_sha_row, $t_project_id );
	if( $t_result === false ) {
		return false;
	}

	$t_result['filename'] = basename( $t_row['git_path'] );
	return $t_result;
}

/**
 * Promote only a changed document file. A staged upload uses its recorded
 * commit; an external edit uses the last commit affecting its registered path.
 * Unrelated repository commits never advance this document's reference.
 */
function file_dwg_primary_sync_head( int $p_dwg_id, int $p_acting_user_id, string $p_expected_sha = '' ): void {
	$t_revision = file_dwg_git_head_info( $p_dwg_id );
	if( !$t_revision || !$t_revision['has_draft'] || $t_revision['stale'] ) {
		throw new ClientException( 'No current document Draft is available to promote',
			ERROR_INVALID_FIELD_VALUE, array( 'draft' ) );
	}
	if( $p_expected_sha !== '' && !hash_equals( $p_expected_sha, $t_revision['sha'] ) ) {
		throw new ClientException( 'The Draft changed while approval was pending',
			ERROR_INVALID_FIELD_VALUE, array( 'draft' ) );
	}
	$t_on_record = file_dwg_primary_get( $p_dwg_id );
	if( !$t_on_record ) {
		trigger_error( ERROR_GENERIC, ERROR );
	}
	$t_staged = file_dwg_primary_draft_get( $p_dwg_id );
	$t_source = $t_staged ?: $t_on_record;
	file_dwg_primary_register( $p_dwg_id, $p_acting_user_id,
		$t_source['git_path'], $t_revision['sha'], $t_source['description'], true, $t_source['file_type'] );
	if( $t_staged ) {
		db_param_push();
		db_query( 'DELETE FROM {dwg_primary_draft} WHERE dwg_id=' . db_param(), array( $p_dwg_id ) );
	}
}

/**
 * The tip commit of the branch a document was registered on, falling back to
 * the repository's HEAD.
 *
 * A document's Draft is whatever its own release line has advanced to, not
 * whatever the repository's HEAD happens to name.  Following git_branch is
 * what lets two documents track two branches of one repository — a release
 * line per maintained version — and it also keeps a document working when
 * the bare repo's HEAD names a branch that does not exist, which is the state
 * an empty Doctis repository is created in (see the post-receive hook).
 *
 * @param string $p_bare
 * @param string $p_branch  The row's git_branch; '' falls straight back to HEAD.
 * @return string  40-char commit SHA, or '' when neither resolves.
 */
function file_dwg_git_branch_tip( string $p_bare, string $p_branch ): string {
	foreach( array( $p_branch === '' ? null : 'refs/heads/' . $p_branch, 'HEAD' ) as $t_rev ) {
		if( $t_rev === null ) {
			continue;
		}
		$t_sha = trim( (string)shell_exec(
			'git --git-dir=' . escapeshellarg( $p_bare )
			. ' rev-parse --verify -q ' . escapeshellarg( $t_rev ) . ' 2>/dev/null'
		) );
		if( preg_match( '/^[0-9a-f]{40}$/', $t_sha ) ) {
			return $t_sha;
		}
	}
	return '';
}

/**
 * Whether a branch exists in a bare repository.
 *
 * A document that names a branch which has since been deleted must not fall
 * back to HEAD: it would silently start tracking a different line, and a
 * manager could promote one line's work on to another line's record.  Only a
 * row with no branch at all falls back.  Deletion is refused under the
 * document push policy, so this arises on source repositories.
 *
 * @param string $p_bare
 * @param string $p_branch
 * @return bool
 */
function file_dwg_git_branch_exists( string $p_bare, string $p_branch ): bool {
	if( $p_branch === '' ) {
		return false;
	}
	exec( 'git --git-dir=' . escapeshellarg( $p_bare ) . ' show-ref --verify --quiet '
		. escapeshellarg( 'refs/heads/' . $p_branch ) . ' 2>/dev/null', $t_out, $t_rc );
	return $t_rc === 0;
}

/**
 * Whether a commit is in a branch's history: the tip or one of its ancestors.
 *
 * A source record names one branch, and that branch is the only provenance
 * it states -- "release v1.2 of the master line".  A commit outside it would
 * make the record say something untrue, so registration refuses one (see
 * doc/DOCTIS-GIT-USER-MANUAL.md, "Releases come from their line's branch").
 *
 * @param string $p_bare   Bare repository path.
 * @param string $p_sha    Commit SHA.
 * @param string $p_branch Branch name, without refs/heads/.
 * @return bool false also when the branch or the commit does not exist.
 */
function file_dwg_git_commit_on_branch( string $p_bare, string $p_sha, string $p_branch ): bool {
	if( $p_sha === '' || !file_dwg_git_branch_exists( $p_bare, $p_branch ) ) {
		return false;
	}
	exec( 'git --git-dir=' . escapeshellarg( $p_bare ) . ' merge-base --is-ancestor '
		. escapeshellarg( $p_sha ) . ' ' . escapeshellarg( 'refs/heads/' . $p_branch ) . ' 2>/dev/null',
		$t_out, $t_rc );
	return $t_rc === 0;
}

/** Return the Git object ID for one file at a commit, or null if absent. */
function file_dwg_git_object_sha( string $p_bare, string $p_commit, string $p_path ): ?string {
	$t_sha = trim( (string)shell_exec(
		'git --git-dir=' . escapeshellarg( $p_bare ) . ' rev-parse --verify '
		. escapeshellarg( $p_commit . ':' . $p_path ) . ' 2>/dev/null'
	) );
	return preg_match( '/^[0-9a-f]{40}$/', $t_sha ) ? $t_sha : null;
}

/** Return Git's commit date and author for a full commit SHA. */
function file_dwg_git_commit_metadata( string $p_bare, string $p_sha ): ?array {
	$t_output = trim( (string)shell_exec(
		'git --git-dir=' . escapeshellarg( $p_bare )
		. ' show -s --format="%H%x1f%at%x1f%aN" ' . escapeshellarg( $p_sha ) . ' 2>/dev/null'
	) );
	$t_parts = explode( "\x1f", $t_output, 3 );
	if( count( $t_parts ) !== 3 || $t_parts[0] !== $p_sha ) {
		return null;
	}
	return array( 'date' => (int)$t_parts[1], 'author' => $t_parts[2] );
}

/**
 * Describe the current document-specific Draft. A repository-wide HEAD move
 * alone is not a revision: compare the file object at On Record with the one
 * at HEAD. An explicit staged upload retains its recorded commit and path.
 *
 * sha is the revision to download/promote, while head_sha is the repository
 * HEAD used to check whether the staged path has changed in the meantime.
 * missing identifies an externally removed path; stale identifies a staged
 * Draft whose file has since changed at HEAD.
 */
function file_dwg_git_head_info( int $p_dwg_id ): ?array {
	$t_on_record = file_dwg_primary_get( $p_dwg_id );
	if( !$t_on_record ) {
		return null;
	}
	$t_project_id = dwg_get_field( $p_dwg_id, 'project_id' );
	$t_bare = dwg_project_bare_repo_path( $t_project_id );
	if( $t_bare === '' || !is_dir( $t_bare ) ) {
		return null;
	}
	# A record whose branch has been deleted tracks nothing: falling back to
	# HEAD would quietly follow a different line.  Reported so the view page
	# can say so, and with no Draft, which also blocks promotion.
	# A frozen release is pinned at its commit: later work on the line is a
	# matter for the line's own record, or for the next release.
	if( dwg_is_frozen( $p_dwg_id ) ) {
		$t_meta = file_dwg_git_commit_metadata( $t_bare, $t_on_record['git_sha'] );
		return array(
			'sha'            => $t_on_record['git_sha'],
			'head_sha'       => $t_on_record['git_sha'],
			'date'           => $t_meta !== null ? $t_meta['date'] : 0,
			'author'         => $t_meta !== null ? $t_meta['author'] : '',
			'filename'       => $t_on_record['filename'],
			'git_path'       => $t_on_record['git_path'],
			'has_draft'      => false,
			'missing'        => false,
			'stale'          => false,
			'branch_missing' => false,
			'frozen'         => true,
		);
	}

	$t_branch = (string)$t_on_record['git_branch'];
	if( $t_branch !== '' && !file_dwg_git_branch_exists( $t_bare, $t_branch ) ) {
		$t_meta = file_dwg_git_commit_metadata( $t_bare, $t_on_record['git_sha'] );
		return array(
			'sha'            => $t_on_record['git_sha'],
			'head_sha'       => $t_on_record['git_sha'],
			'date'           => $t_meta !== null ? $t_meta['date'] : 0,
			'author'         => $t_meta !== null ? $t_meta['author'] : '',
			'filename'       => $t_on_record['filename'],
			'git_path'       => $t_on_record['git_path'],
			'has_draft'      => false,
			'missing'        => false,
			'stale'          => false,
			'branch_missing' => true,
			'frozen'         => false,
		);
	}

	$t_head_sha = file_dwg_git_branch_tip( $t_bare, $t_branch );
	if( $t_head_sha === '' ) {
		return null;
	}

	$t_staged = file_dwg_primary_draft_get( $p_dwg_id );
	$t_path = $t_staged ? $t_staged['git_path'] : $t_on_record['git_path'];
	$t_is_tree = file_dwg_primary_is_tree( $t_staged ?: $t_on_record );
	$t_current_object = file_dwg_git_object_sha( $t_bare, $t_head_sha, $t_path );
	$t_missing = $t_current_object === null;
	$t_stale = false;
	$t_has_draft = false;
	$t_filename = $t_missing ? null
		: ( $t_is_tree ? file_dwg_tree_display_name( (int)$t_project_id, $t_path ) : basename( $t_path ) );

	if( $t_staged ) {
		$t_staged_object = file_dwg_git_object_sha( $t_bare, $t_staged['git_sha'], $t_path );
		if( $t_staged_object === null ) {
			return null;
		}
		$t_sha = $t_staged['git_sha'];
		$t_has_draft = true;
		$t_stale = $t_current_object !== $t_staged_object;
		$t_filename = $t_staged['filename'];
	} elseif( $t_missing ) {
		# The old path was removed outside Doctis; its new path is unknown.
		$t_sha = $t_head_sha;
	} else {
		$t_on_record_object = file_dwg_git_object_sha(
			$t_bare, $t_on_record['git_sha'], $t_on_record['git_path']
		);
		if( $t_on_record_object === null ) {
			return null;
		}
		if( $t_current_object === $t_on_record_object ) {
			$t_sha = $t_on_record['git_sha'];
		} else {
			# Use the most recent commit for this path, not the repository HEAD
			# after unrelated documents have been edited.
			# git refuses an empty pathspec; "." is how it spells "every path",
			# which is what a repository-rooted source release records.
			$t_sha = trim( (string)shell_exec(
				'git --git-dir=' . escapeshellarg( $t_bare )
				. ' log -1 --format=%H ' . escapeshellarg( $t_head_sha )
				. ' -- ' . escapeshellarg( $t_path === '' ? '.' : $t_path ) . ' 2>/dev/null'
			) );
			if( !preg_match( '/^[0-9a-f]{40}$/', $t_sha ) ) {
				return null;
			}
			$t_has_draft = true;
		}
	}

	$t_metadata = file_dwg_git_commit_metadata( $t_bare, $t_sha );
	if( $t_metadata === null ) {
		return null;
	}
	return array(
		'sha'            => $t_sha,
		'head_sha'       => $t_head_sha,
		'date'           => $t_metadata['date'],
		'author'         => $t_metadata['author'],
		'filename'       => $t_filename,
		'git_path'       => $t_path,
		'has_draft'      => $t_has_draft,
		'missing'        => $t_missing,
		'stale'          => $t_stale,
		'branch_missing' => false,
		'frozen'         => false,
	);
}

/**
 * Validate a candidate git tag name against the rules enforced by git itself.
 *
 * Permitted characters: letters, digits, hyphens, underscores, dots,
 * forward-slashes (hierarchical tags).  Additional git constraints checked:
 *   - must not be empty
 *   - must not start with a dot or a hyphen
 *   - must not contain ".." (ambiguous reference)
 *   - must not contain whitespace, NUL, or the characters ^ : ~ ? * [ \ @{
 *   - must not end with ".lock" or "."
 *
 * @param string $p_tag_name
 * @return bool  true when the name is valid
 */
function file_dwg_git_tag_name_valid( string $p_tag_name ): bool {
	if( $p_tag_name === '' ) {
		return false;
	}
	# Must not start with dot or hyphen
	if( $p_tag_name[0] === '.' || $p_tag_name[0] === '-' ) {
		return false;
	}
	# Must not end with dot or ".lock"
	if( substr( $p_tag_name, -1 ) === '.' || substr( $p_tag_name, -5 ) === '.lock' ) {
		return false;
	}
	# Must not contain ".."
	if( strpos( $p_tag_name, '..' ) !== false ) {
		return false;
	}
	# Whitespace and git-reserved characters
	if( preg_match( '/[\x00-\x20\x7f ~^:?*\[\\\\@{]/', $p_tag_name ) ) {
		return false;
	}
	# Only allow the safe subset we advertise: letters, digits, -, _, ., /
	if( !preg_match( '/^[a-zA-Z0-9._\-\/]+$/', $p_tag_name ) ) {
		return false;
	}
	return true;
}

/**
 * Apply a git lightweight tag to the commit SHA recorded in {dwg_primary_file}
 * for the given document.  The tag is created in the project's bare repository.
 *
 * @param int    $p_dwg_id
 * @param string $p_tag_name  Already-validated tag name.
 * @return string  One of: 'ok', 'exists', 'error'
 */
function file_dwg_git_tag( int $p_dwg_id, string $p_tag_name ): string {
	$t_row = file_dwg_primary_get( $p_dwg_id );
	if( !$t_row ) {
		return 'error';
	}

	$t_project_id = dwg_get_field( $p_dwg_id, 'project_id' );
	$t_bare       = dwg_project_bare_repo_path( $t_project_id );
	$t_sha        = $t_row['git_sha'];

	# Check whether the tag already exists.
	$t_check = shell_exec(
		'git --git-dir=' . escapeshellarg( $t_bare ) .
		' rev-parse --verify ' . escapeshellarg( 'refs/tags/' . $p_tag_name ) . ' 2>/dev/null'
	);
	if( trim( (string)$t_check ) !== '' ) {
		return 'exists';
	}

	$t_out = [];
	$t_rc  = 0;
	exec(
		'git --git-dir=' . escapeshellarg( $t_bare ) .
		' tag ' . escapeshellarg( $p_tag_name ) . ' ' . escapeshellarg( $t_sha ) . ' 2>&1',
		$t_out, $t_rc
	);

	return $t_rc === 0 ? 'ok' : 'error';
}

/**
 * Create an empty git commit on the project working tree for diagnostics.
 * It does not create a document-specific Draft or change an approval state.
 *
 * @param int $p_dwg_id
 * @param int $p_user_id  Doctis user attributed as git author of the commit.
 * @throws ServiceException
 */
function file_dwg_git_touch( int $p_dwg_id, int $p_user_id ): void {
	# Replicate the HOME / author env setup from GitFileStorageBackend.
	$t_www_data_home = posix_getpwuid( posix_getuid() )['dir'] ?? '/var/www';
	putenv( 'HOME=' . $t_www_data_home );

	$t_author_name  = user_get_name( $p_user_id );
	$t_author_email = user_get_email( $p_user_id );
	if( !is_blank( $t_author_name ) ) {
		putenv( 'GIT_AUTHOR_NAME='    . $t_author_name );
		putenv( 'GIT_COMMITTER_NAME=' . $t_author_name );
	}
	if( !is_blank( $t_author_email ) ) {
		putenv( 'GIT_AUTHOR_EMAIL='    . $t_author_email );
		putenv( 'GIT_COMMITTER_EMAIL=' . $t_author_email );
	}

	$t_project_id = dwg_get_field( $p_dwg_id, 'project_id' );
	$t_repo_id    = repository_association_use_storage( (int)$t_project_id, true );
	$t_paths      = repository_ensure_on_disk( $t_repo_id );
	$t_worktree   = $t_paths['worktree'];

	dwg_git_worktree_sync( $t_worktree );

	try {
		$t_git        = new \CzProject\GitPhp\Git;
		$t_repo       = $t_git->open( $t_worktree );
		$t_commit_msg = 'git-touch: dwg_id=' . $p_dwg_id . ' by ' . $t_author_name;
		$t_repo->commit( $t_commit_msg, ['--allow-empty'] );
		$t_branch = $t_repo->getCurrentBranchName();
		$t_repo->push( ['origin', $t_branch] );
	} catch( \CzProject\GitPhp\GitException $e ) {
		$t_result = $e->getRunnerResult();
		$t_stderr = $t_result ? implode( "\n", $t_result->getErrorOutput() ) : '(no result)';
		throw new \Mantis\Exceptions\ServiceException(
			'Git touch failed: ' . $e->getMessage() . ' | stderr: ' . $t_stderr,
			ERROR_GENERIC
		);
	}
}
