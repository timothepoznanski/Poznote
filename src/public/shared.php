<?php
/**
 * Unified Shares page - Shows both shared notes and shared folders
 * with a filter bar to search and toggle between notes/folders/all.
 */
require_once __DIR__ . '/../page_bootstrap.php';
require_once __DIR__ . '/../share_passwords.php';

$pageWorkspace = trim(getWorkspaceFilter());
$currentLang = getUserLanguage();

// ── Fetch shared folders server-side for the unified shares page ──
$workspace = $pageWorkspace;

$query = "SELECT id, name, parent_id, workspace, icon, display_order FROM folders";
$params = [];
if (!empty($workspace)) {
	$query .= " WHERE workspace = ?";
	$params[] = $workspace;
}
$query .= " ORDER BY CASE WHEN display_order > 0 THEN 0 ELSE 1 END, display_order, name COLLATE NOCASE";
$stmt = $con->prepare($query);
$stmt->execute($params);
$allFolders = [];
while ($f = $stmt->fetch(PDO::FETCH_ASSOC)) {
	$allFolders[$f['id']] = $f;
}

$stmt = $con->query("SELECT * FROM shared_folders");
$sharedEntries = [];
while ($se = $stmt->fetch(PDO::FETCH_ASSOC)) {
	$sharedEntries[$se['folder_id']] = $se;
}

$shared_folders = [];
foreach ($allFolders as $fid => $f) {
	$directEntry = $sharedEntries[$fid] ?? null;
	$viaEntry = null;

	$curr = $f;
	$maxDepth = 20;
	$depth = 0;
	while ($curr['parent_id'] !== null && $depth < $maxDepth) {
		$parentId = $curr['parent_id'];
		if (isset($sharedEntries[$parentId])) {
			$viaEntry = $sharedEntries[$parentId];
			break;
		}
		if (!isset($allFolders[$parentId])) {
			$stmtP = $con->prepare("SELECT id, name, parent_id, workspace, icon, display_order FROM folders WHERE id = ?");
			$stmtP->execute([$parentId]);
			$pCell = $stmtP->fetch(PDO::FETCH_ASSOC);
			if ($pCell) {
				if (isset($sharedEntries[$pCell['id']])) {
					$viaEntry = $sharedEntries[$pCell['id']];
					break;
				}
				$curr = $pCell;
			} else {
				break;
			}
		} else {
			$curr = $allFolders[$parentId];
		}
		$depth++;
	}

	if ($directEntry || $viaEntry) {
		$entry = $directEntry ?: $viaEntry;
		$stmtNote = $con->prepare("SELECT COUNT(*) FROM entries WHERE folder_id = ? AND trash = 0");
		$stmtNote->execute([$fid]);
		$noteCount = $stmtNote->fetchColumn();

		$shared_folders[] = [
			'id'              => $directEntry ? $directEntry['id'] : null,
			'folder_id'       => $fid,
			'parent_id'       => $f['parent_id'] !== null ? (int)$f['parent_id'] : null,
			'token'           => $entry['token'],
			'created'         => $entry['created'],
			'indexable'       => $entry['indexable'],
			'password'        => !empty($entry['password']),
			'passwordValue'   => poznoteDecryptSharePassword($entry['password_encrypted'] ?? ''),
			'allowed_users'   => !empty($entry['allowed_users']) ? json_decode($entry['allowed_users'], true) : null,
			'disabled'        => (int)($entry['disabled'] ?? 0),
			'folder_name'     => $f['name'],
			'note_count'      => (int)$noteCount,
			'is_direct'       => (bool)$directEntry,
			'folder_path'     => getFolderPath($fid, $con),
			'public_url'      => '/folder/' . urlencode($entry['token']),
		];
	}
}

usort($shared_folders, function($a, $b) {
	return strcasecmp($a['folder_path'], $b['folder_path']);
});
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars($currentLang, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<head>
	<meta charset="utf-8"/>
	<meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1"/>
	<meta name="viewport" content="width=device-width, initial-scale=1, minimum-scale=1, maximum-scale=1"/>
	<title><?php echo getPageTitle(); ?></title>
	<meta name="color-scheme" content="dark light">
	<script src="js/theme-init.js?v=<?php echo rawurlencode(poznoteGetThemeAssetVersion()); ?>"></script>
	<script src="js/session-guard.js?v=<?php echo rawurlencode(poznoteGetThemeAssetVersion()); ?>"></script>
	<?php poznoteRenderStylesheets('shared'); ?>
	<script src="js/theme-manager.js?v=<?php echo rawurlencode(poznoteGetThemeAssetVersion()); ?>"></script>
	<?php poznoteRenderBrandIcons(); ?>
	<?php poznoteRenderUiCustomizationBootstrap(); ?>
</head>
<body class="shared-page shared-table-page shares-list-page has-icon-sidebar"
      data-workspace="<?php echo htmlspecialchars($pageWorkspace, ENT_QUOTES, 'UTF-8'); ?>"
      data-txt-error="<?php echo t_h('common.error', [], 'Error'); ?>"
      data-txt-untitled="<?php echo t_h('common.untitled', [], 'Untitled'); ?>"
	data-txt-edit-token="<?php echo t_h('index.public_modal.manage', [], 'Edit'); ?>"
	data-txt-password-label="<?php echo t_h('index.public_modal.password', [], 'Password (optional)'); ?>"
      data-txt-network-error="<?php echo t_h('common.network_error', [], 'Network error'); ?>"
      data-txt-open="<?php echo t_h('public.actions.open', [], 'Open public view'); ?>"
      data-txt-revoke="<?php echo t_h('public.actions.revoke', [], 'Revoke'); ?>"
      data-txt-revoke-modal-text-via-folder="<?php echo t_h('public.revoke_modal.text_via_folder', [], 'This note is shared through a folder. You can make just this note inaccessible; the folder share and its other notes are not affected.'); ?>"
      data-txt-revoke-modal-text-via-folder-disabled="<?php echo t_h('public.revoke_modal.text_via_folder_disabled', [], 'This note is currently inaccessible. You can make it accessible again through its folder share.'); ?>"
      data-txt-revoke-modal-text-via-folder-parent-disabled="<?php echo t_h('public.revoke_modal.text_via_folder_parent_disabled', [], 'This note is inaccessible because its folder share has been made inaccessible. Make the folder share accessible again to restore access.'); ?>"
      data-txt-revoke-modal-text-subfolder="<?php echo t_h('public.revoke_modal.text_subfolder', [], 'This folder is shared through a parent folder. You can make just this folder inaccessible, with everything it contains; the parent folder\'s share and the rest of its content are not affected.'); ?>"
      data-txt-revoke-modal-text-subfolder-disabled="<?php echo t_h('public.revoke_modal.text_subfolder_disabled', [], 'This folder is currently inaccessible, with everything it contains. You can make it accessible again through the parent folder\'s share.'); ?>"
      data-txt-revoke-modal-text-subfolder-parent-disabled="<?php echo t_h('public.revoke_modal.text_subfolder_parent_disabled', [], 'This folder is inaccessible because the share of a parent folder has been made inaccessible. Make that share accessible again to restore access.'); ?>"
      data-txt-password-modal-title="<?php echo t_h('public.password_modal.title', [], 'Password'); ?>"
      data-txt-password-modal-text="<?php echo t_h('public.password_modal.text', [], 'This note is protected by the password of the shared folder it is in. You can make it open without a password: only this note is affected, the folder share and its other notes stay protected.'); ?>"
      data-txt-password-modal-text-exempt="<?php echo t_h('public.password_modal.text_exempt', [], 'This note opens without a password, although the shared folder it is in is protected by one. You can protect it again with that password.'); ?>"
      data-txt-password-remove="<?php echo t_h('public.password_modal.remove', [], 'Remove the password for this note'); ?>"
      data-txt-password-restore="<?php echo t_h('public.password_modal.restore', [], 'Ask for the password again'); ?>"
      data-txt-password-restore-folder="<?php echo t_h('public.password_modal.restore_folder', [], 'Ask for the folder’s password again'); ?>"
      data-txt-password-inherited-help="<?php echo t_h('public.password_inherited_help', [], 'The shared folder has a password. Click to make this note open without a password.'); ?>"
      data-txt-password-exempt-help="<?php echo t_h('public.password_exempt_help', [], 'This note opens without a password, although its shared folder is protected by one. Click to protect it again.'); ?>"
      data-txt-password-own-help="<?php echo t_h('public.password_own_help', [], 'This share has a password. Click to remove it.'); ?>"
      data-txt-password-own-and-parent-help="<?php echo t_h('public.password_own_and_parent_help', [], 'Two passwords: this share link’s own, and a parent folder share’s. Click to remove either, or both.'); ?>"
      data-txt-password-own-folder-waived-help="<?php echo t_h('public.password_own_folder_waived_help', [], 'This share has a password. The shared folder’s password is waived for this note.'); ?>"
      data-txt-password-modal-text-own-note-waived="<?php echo t_h('public.password_modal.text_own_note_waived', [], 'The share link of this note is protected by a password of its own. The shared folder it is in has a password too, which this note is exempted from.'); ?>"
      data-txt-password-remove-own-link="<?php echo t_h('public.password_modal.remove_own_link', [], 'Remove this link’s password'); ?>"
      data-txt-password-remove-both="<?php echo t_h('public.password_modal.remove_both', [], 'Remove both passwords'); ?>"
      data-txt-password-remove-folder-for-note="<?php echo t_h('public.password_modal.remove_folder_for_note', [], 'Remove the folder’s password for this note'); ?>"
      data-txt-password-parent-folder-help="<?php echo t_h('public.password_parent_folder_help', [], 'The parent folder’s share has a password.'); ?>"
      data-txt-password-remove-own="<?php echo t_h('public.password_modal.remove_own', [], 'Remove the password'); ?>"
      data-txt-password-modal-text-own-note="<?php echo t_h('public.password_modal.text_own_note', [], 'The share link of this note is protected by a password of its own. You can remove it: the link then opens without asking for anything.'); ?>"
      data-txt-password-modal-text-own-note-folder="<?php echo t_h('public.password_modal.text_own_note_folder', [], 'This note asks for two passwords: the one of its own share link, and the one of the shared folder it is in. You can remove either one, or both; the folder’s password stays in place for its other notes.'); ?>"
      data-txt-password-modal-text-own-folder="<?php echo t_h('public.password_modal.text_own_folder', [], 'This folder share is protected by a password. You can remove it: the link, and the notes it holds, then open without asking for anything.'); ?>"
      data-txt-share-disabled-help="<?php echo t_h('public.disabled_help', [], 'This share is inaccessible: the link no longer works. Click to make it accessible again.'); ?>"
	data-txt-note-shared-through-folder="<?php echo t_h('public.note_shared_through_folder', [], 'Note shared through a parent folder'); ?>"
	data-txt-folder-shared-through-parent="<?php echo t_h('public.folder_shared_through_parent', [], 'Folder shared through parent folder'); ?>"
      data-txt-no-filter-results="<?php echo t_h('public.no_filter_results', [], 'No notes match your search.'); ?>"
	data-txt-table-name="<?php echo t_h('public.table.name', [], 'Name'); ?>"
	data-txt-table-access="<?php echo t_h('oauth_authorize.level_label', [], 'Access'); ?>"
	data-txt-access-read-only="<?php echo t_h('index.task_permissions.read_only', [], 'Read only'); ?>"
	data-txt-access-check-only="<?php echo t_h('index.task_permissions.check_only', [], 'Check or uncheck only'); ?>"
	data-txt-access-edit="<?php echo t_h('workspaces.share.options.can_edit', [], 'Can edit'); ?>"
	data-txt-access-switch-help="<?php echo t_h('public.access_switch_help', [], '{{access}}. Click to switch to “{{next}}”.'); ?>"
	data-txt-access-switch-folder-help="<?php echo t_h('public.access_switch_folder_help', [], '{{access}}. Click to switch to “{{next}}”. This also changes all the notes and subfolders inside that have no share of their own.'); ?>"
	data-txt-access-parent-folder-help="<?php echo t_h('public.access_parent_folder_help', [], '{{access}}. Set by the share of the parent folder.'); ?>"
	data-txt-table-token="<?php echo t_h('public.table.token', [], 'Token'); ?>"
	data-txt-token-help="<?php echo t_h('public.token_help', [], "The custom link is the unique part you choose in the public URL. With project-2026, for example:\nNote:\nhttps://your-domain.example/project-2026\nFolder:\nhttps://your-domain.example/folder/project-2026"); ?>"
	data-txt-table-actions="<?php echo t_h('public.table.actions', [], 'Actions'); ?>"
      data-txt-cancel="<?php echo t_h('common.cancel', [], 'Cancel'); ?>"
      data-txt-via-folder="<?php echo t_h('public.via_folder', [], 'Shared via folder'); ?>"
	data-txt-restricted-badge="<?php echo t_h('public.restricted_badge', [], 'Restricted'); ?>"
	data-txt-restricted-help="<?php echo t_h('public.restricted_help', [], 'When restricted, only the listed users can access this share after logging in.'); ?>"
      data-txt-shared-by="<?php echo t_h('public.shared_by', [], 'Shared by'); ?>"
      data-txt-copy-url="<?php echo t_h('public.actions.copy_url', [], 'Copy URL'); ?>"
      data-txt-url-copied="<?php echo t_h('public.actions.url_copied', [], 'URL copied!'); ?>"
      data-txt-login-required-title="<?php echo t_h('public.login_required_title', [], 'Login Required'); ?>"
	data-txt-access-denied-title="<?php echo t_h('public.access_denied_title', [], 'Access Denied'); ?>"
	data-txt-expand-folder="<?php echo t_h('public.expand_folder', [], 'Expand folder'); ?>"
	data-txt-collapse-folder="<?php echo t_h('public.collapse_folder', [], 'Collapse folder'); ?>"
	data-txt-expand-all="<?php echo t_h('public.expand_all', [], 'Expand all'); ?>"
	data-txt-collapse-all="<?php echo t_h('public.collapse_all', [], 'Collapse all'); ?>">

	<!-- Shared folders data from PHP -->
	<script<?php echo poznoteScriptNonceAttribute(); ?>>
		window.__sharedFoldersData = <?php echo json_encode($shared_folders, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
	</script>

	<?php include __DIR__ . '/../icon_sidebar.php'; ?>
	<?php include __DIR__ . '/../share_settings_config.php'; ?>

	<div class="shared-container">
		<h1 class="poznote-page-title"><span class="poznote-page-title-name"><i class="lucide lucide-share-2"></i> <?php echo t_h('home.shares', [], 'Shares'); ?></span> <?php echo poznoteRenderPageTitleWorkspace($pageWorkspace); ?></h1>

		
		<div class="shared-filter-bar initially-hidden" id="sharedFilterBar">
			<?php // As on offline_notes.php: the magnifier of the filter (js/search-toggle.js), then
			// the expand/collapse chevron. No sort: the list follows the order of the sidebar ?>
			<div class="filter-type-buttons pz-search-row">
				<?php echo poznoteRenderSearchToggle('sharedFilterWrapper', t('public.filter_placeholder', [], 'Filter by name or token...'), 'pz-toolbar-btn'); ?>
				<div class="filter-input-wrapper pz-search-collapsible is-search-collapsed" id="sharedFilterWrapper">
					<input 
						type="text" 
						id="filterInput" 
						class="filter-input" 
						placeholder="<?php echo t_h('public.filter_placeholder', [], 'Filter by name or token...'); ?>"
					/>
					<button id="clearFilterBtn" class="clear-filter-btn initially-hidden">
						<i class="lucide lucide-x"></i>
					</button>
				</div>
				<?php // Its chevron alone, its label in the tooltip (js/shared-page.js) ?>
				<div class="shared-filter-tree-actions initially-hidden" id="sharedTreeToolbar">
					<button type="button" id="toggleAllFoldersBtn" class="pz-toolbar-btn" title="<?php echo t_h('public.expand_all', [], 'Expand all'); ?>" aria-label="<?php echo t_h('public.expand_all', [], 'Expand all'); ?>">
						<i class="lucide lucide-chevron-down"></i>
					</button>
				</div>
			</div>
		</div>
		
		<div class="shared-content">
			<div id="loadingSpinner" class="loading-spinner">
				<i class="lucide lucide-loader-2 lucide-spin"></i>
				<?php echo t_h('common.loading', [], 'Loading...'); ?>
			</div>
			<div id="sharedItemsContainer"></div>
			<div id="emptyMessage" class="empty-message initially-hidden">
				<p class="shares-empty-title"><?php echo t_h('public.no_shares', [], 'No shares yet.'); ?></p>
				<p><?php echo t_h('public.no_shares_hint', [], 'Sharing gives a note or a folder a link that opens in any browser, without a Poznote account.'); ?></p>
				<ul class="shares-empty-steps">
					<li><i class="lucide lucide-file-text" aria-hidden="true"></i><span><?php
						// The icon of the toolbar button itself, put in once the text is escaped
						echo str_replace(
							'{{icon}}',
							'<i class="lucide lucide-share-2" role="img" aria-label="' . t_h('index.toolbar.share_note', [], 'Share') . '"></i>',
							t_h('public.no_shares_note', ['share' => t('notes_list.note_actions.share_note', [], 'Share note')], 'To share a note, open it and click {{icon}} in its toolbar, or choose "{{share}}" in its menu in the sidebar.')
						);
					?></span></li>
					<li><i class="lucide lucide-folder" aria-hidden="true"></i><span><?php echo t_h('public.no_shares_folder', ['share' => t('notes_list.folder_actions.share_folder', [], 'Share')], 'To share a folder, choose "{{share}}" in its menu in the sidebar. Its notes and subfolders are shared with it.'); ?></span></li>
					<li><i class="lucide lucide-settings" aria-hidden="true"></i><span><?php
						echo t_h('public.no_shares_options', [], 'You can then protect the link with a password, allow editing, or revoke it at any time.');
						// Not said where the share dialog does not offer it (share_settings_config.php)
						if (poznoteCanTargetOtherUsers() && !poznoteIsUiElementHidden('share:restrict-users')) {
							echo ' ' . t_h('public.no_shares_restrict', [], 'You can also restrict it to some users of this instance, who sign in to open it.');
						}
					?></span></li>
				</ul>
				<p><?php echo t_h('public.no_shares_list', [], 'The shares of this workspace will be listed here, along with what other users share with you.'); ?></p>
			</div>
		</div>
	</div>
	
	<script src="<?php echo poznoteAsset('js/navigation.js'); ?>"></script>
	<script src="<?php echo poznoteAsset('js/icon-sidebar-toggle.js'); ?>"></script>
	<script src="<?php echo poznoteAsset('js/pwa-helpers.js'); ?>"></script>
	<script src="<?php echo poznoteAsset('js/share-settings-modal.js'); ?>"></script>
	<?php // The "..." menu of each row on a phone ?>
	<script src="<?php echo poznoteAsset('js/row-actions-menu.js'); ?>"></script>
	<script src="js/shared-page.js?v=<?php echo @filemtime('js/shared-page.js') ?: time(); ?>"></script>
	<script src="<?php echo poznoteAsset('js/search-toggle.js'); ?>"></script>
</body>
</html>
