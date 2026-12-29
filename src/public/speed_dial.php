<?php
/**
 * Speed dial (issue #1714): the notes of a workspace tagged "speed-dial", as a
 * launcher. A note with one web link, or none, is a tile: it opens that link or
 * the note itself, and shows the note's first image, else the favicon of the
 * link's site, else the first letter of the title. A note with several links is
 * a group: its title as a label (a click opens the note, a right click sets its
 * colour), then a tile per link, with the horizontal rules of the note drawn
 * where they are written.
 * Tiles and groups are dragged like the dashboard's cards
 * (js/speed-dial.js), ranked in entries.speed_dial_order.
 * The same items can be laid out as a list instead (discussion #1881): a
 * column per group, a line per link. The view, the tile size and the list's
 * icon size are kept in the browser (js/speed-dial.js), not in the account.
 */
require_once __DIR__ . '/../page_bootstrap.php';
require_once __DIR__ . '/../lib/note-sort.php';
require_once __DIR__ . '/../lib/speed-dial.php';
require_once __DIR__ . '/../lib/favicon.php';

function speedDialLetter(string $text): string {
    return mb_strtoupper(mb_substr($text, 0, 1, 'UTF-8'), 'UTF-8');
}

/** The tile of one link of a group, named after the link or its site. */
function speedDialBuildLinkTile(array $link): array {
    $label = $link['label'] !== '' ? $link['label'] : poznoteSpeedDialHostLabel($link['url']);
    return [
        'label'   => $label,
        'letter'  => speedDialLetter($label),
        'link'    => $link['url'],
        'image'   => $link['image'],
        // The link's own image, which "Change icon" can take away
        'ownIcon' => $link['image'] !== null,
        // No image of its own: the icon of the link's page (lib/favicon.php)
        'favicon' => $link['image'] === null ? poznoteFaviconPageUrl($link['url']) : null,
    ];
}

// The tiles of a group, each with the line of the note its link is on, which
// a drag in the tile view moves (js/speed-dial.js)
function speedDialPlaceLinkTiles(array $rows, array $lines): array {
    $index = 0;
    return array_map(static function ($row) use ($lines, &$index) {
        return array_map(static function ($link) use ($lines, &$index) {
            $tile = speedDialBuildLinkTile($link);
            $tile['line'] = $lines[$index]['line'] ?? null;
            $tile['movable'] = $lines[$index]['movable'] ?? false;
            $index++;
            return $tile;
        }, $row);
    }, $rows);
}

// How the speed dial works (the ? button, and the page while it is empty):
// what can not be guessed from the page, an example, then a line on the
// buttons, which tell the rest
function speedDialRenderHelp(string $board, string $startPath): void {
    $sections = [
        ['add', 'Add a tile', 'Choose "Add to speed dial" in the menu of a note or a folder, or give a note the tag "{{tag}}".'],
        ['kinds', 'One link or several', 'A note with one link is a tile, a note with several is a group, one tile per link. A line ---- starts a new row.'],
        ['move', 'Move things around', 'Drag a card, a link, or a whole group by its title: a bar shows where it will land. A link dropped outside the groups becomes a note of its own.'],
        ['start', 'Browser start page', 'Set this address as the start page of your browser. focus=1 also hides the icon rail.'],
    ];
    ?>
    <p class="speed-dial-help-intro"><?php echo t_h('speed_dial.help.intro', [], 'The speed dial turns notes into a page of link tiles.'); ?></p>
    <?php // The same speed dial in both views, one shown at a time (js/speed-dial.js) ?>
    <div class="speed-dial-help-examples">
        <img class="speed-dial-help-example" data-example="tiles" src="<?php echo poznoteAsset('images/speed-dial-example.webp'); ?>" width="604" height="270" alt="<?php echo t_h('speed_dial.help.example_alt', [], 'An example: a group of four links, then four tiles of one link each'); ?>">
        <img class="speed-dial-help-example" data-example="list" src="<?php echo poznoteAsset('images/speed-dial-example-list.webp'); ?>" width="604" height="270" loading="lazy" hidden alt="<?php echo t_h('speed_dial.help.example_list_alt', [], 'The same speed dial as a list: the group in one column, the four tiles of one link in another'); ?>">
        <div class="speed-dial-help-example-switch" role="group">
            <button type="button" class="is-active" data-example="tiles" aria-pressed="true"><?php echo t_h('speed_dial.view_tiles', [], 'Tile view'); ?></button>
            <button type="button" data-example="list" aria-pressed="false"><?php echo t_h('speed_dial.view_list', [], 'List view'); ?></button>
        </div>
    </div>
    <?php foreach ($sections as [$sectionKey, $sectionTitle, $sectionText]): ?>
    <div class="speed-dial-help-section">
        <p class="speed-dial-help-term"><?php echo t_h('speed_dial.help.' . $sectionKey . '_title', [], $sectionTitle); ?></p>
        <?php // Escaped first: the horizontal line (----) is then kept on one line, it is what is typed ?>
        <p class="speed-dial-help-text"><?php echo str_replace('----', '<span class="speed-dial-help-nowrap">----</span>', t_h('speed_dial.help.' . $sectionKey, ['tag' => $board], $sectionText)); ?></p>
        <?php if ($sectionKey === 'start'): ?>
        <code class="speed-dial-help-url" data-path="<?php echo htmlspecialchars($startPath, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($startPath, ENT_QUOTES, 'UTF-8'); ?></code>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
    <p class="speed-dial-help-more"><?php echo t_h('speed_dial.help.more', [], 'The buttons at the top filter the tiles, switch to a list, create another speed dial and change the tile size. The ... menu at the bottom right sets a background image.'); ?></p>
    <?php
}

function speedDialBuildItem(array $note, string $workspace): array {
    $noteId = (int)$note['id'];
    $type = (string)($note['type'] ?? 'markdown');
    $heading = trim((string)($note['heading'] ?? ''));
    if ($heading === '') $heading = t('common.untitled', [], 'Untitled');
    $noteUrl = 'index.php?note=' . $noteId . '&newtab=1' . ($workspace !== '' ? '&workspace=' . urlencode($workspace) : '');

    $raw = (string)@file_get_contents(getEntryFilename($noteId, $type));
    $rows = [];
    if ($type === 'markdown') {
        $rows = poznoteSpeedDialParseMarkdown($raw);
    }
    $links = array_merge(...($rows ?: [[]]));

    if (count($links) > 1) {
        return [
            'id'      => $noteId,
            'heading' => $heading,
            'noteUrl' => $noteUrl,
            'rows'    => speedDialPlaceLinkTiles($rows, poznoteSpeedDialLinkLines($raw)),
        ];
    }

    $preview = buildNoteCardPreview($noteId, $type, false);
    $link = $links[0]['url'] ?? null;
    $image = $links[0]['image'] ?? $preview['image'] ?? null;
    return [
        'id'      => $noteId,
        'noteUrl' => $noteUrl,
        'tile'    => [
            'label'   => $heading,
            'letter'  => speedDialLetter($heading),
            'link'    => $link,
            'image'   => $image,
            'ownIcon' => ($links[0]['image'] ?? null) !== null,
            'line'    => $links ? (poznoteSpeedDialLinkLines($raw)[0]['line'] ?? null) : null,
            'favicon' => $image === null && $link !== null ? poznoteFaviconPageUrl($link) : null,
        ],
    ];
}

/**
 * The icon of a link's site: what is cached for it (lib/favicon.php), tried
 * in order by js/speed-dial.js, or nothing yet, which the page then asks for.
 */
function speedDialFaviconAttributes(string $pageUrl): string {
    global $faviconRestricted;
    $esc = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    $cached = poznoteFaviconCached($pageUrl, $faviconRestricted);
    $attributes = ' data-favicon="' . $esc($pageUrl) . '"';
    if ($cached !== null) {
        $attributes .= " data-icons='" . $esc(json_encode($cached['icons'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . "'";
        if ($cached['dark']) {
            $attributes .= " data-icons-dark='" . $esc(json_encode($cached['dark'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . "'";
        }
        if ($cached['stale']) $attributes .= ' data-favicon-stale="1"';
    }
    return $attributes;
}

/** A tile's link, icon and name: the same on its own or in a group. */
function speedDialRenderLink(array $tile, string $fallbackUrl): void {
    $esc = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    ?>
    <a class="speed-dial-link" draggable="false" href="<?php echo $esc($tile['link'] ?? $fallbackUrl); ?>"<?php echo $tile['link'] !== null ? ' target="_blank" rel="noopener" data-url="' . $esc($tile['link']) . '"' : ''; ?>>
        <span class="speed-dial-icon">
            <span class="speed-dial-letter"><?php echo $esc($tile['letter']); ?></span>
            <?php if ($tile['image'] !== null): ?>
            <img data-src="<?php echo $esc($tile['image']); ?>" alt="" draggable="false" referrerpolicy="no-referrer">
            <?php elseif ($tile['favicon'] !== null): ?>
            <img<?php echo speedDialFaviconAttributes($tile['favicon']); ?> alt="" draggable="false" referrerpolicy="no-referrer">
            <?php endif; ?>
        </span>
        <span class="speed-dial-label"><?php echo $esc($tile['label']); ?></span>
    </a>
    <?php
}

$workspace = trim((string)getWorkspaceFilter());
if ($workspace === '__last_opened__') {
    $workspace = '';
}

// Which speed dial: ?board=<tag>, the default one otherwise
$boards = $workspace !== '' ? poznoteSpeedDialBoards($con, $workspace) : [POZNOTE_SPEED_DIAL_TAG];
$board = POZNOTE_SPEED_DIAL_TAG;
foreach ($boards as $candidate) {
    if (mb_strtolower($candidate, 'UTF-8') === mb_strtolower((string)($_GET['board'] ?? ''), 'UTF-8')) $board = $candidate;
}
$boardKey = poznoteSpeedDialBackgroundKey($board);
$canEditBoards = $workspace !== '' && isActiveAccountOwnedByAuthenticatedUser();

$query = "SELECT id, heading, type, tags, updated, speed_dial_order, speed_dial_column FROM entries WHERE trash = 0 AND tags LIKE ?";
$params = ['%' . POZNOTE_SPEED_DIAL_TAG . '%'];
if ($workspace !== '') {
    $query .= " AND workspace = ?";
    $params[] = $workspace;
}
$stmt = $con->prepare($query);
$stmt->execute($params);

// LIKE also matches "my-speed-dial-notes": the whole tag has to be there
$rows = array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), static fn($note) => poznoteHasSpeedDialTag((string)$note['tags'], $board));
usort($rows, static fn($a, $b) => poznoteComparePlacedOrder($a, $b, 'speed_dial_order'));
$items = array_map(static fn($note) => speedDialBuildItem($note, $workspace) + ['column' => max(0, min(POZNOTE_SPEED_DIAL_MAX_COLUMNS, (int)($note['speed_dial_column'] ?? 0)))], $rows);
// The icons cached for an administrator may come from the LAN: kept apart
$faviconRestricted = poznoteOutboundRestrictedForUser((int)(getAuthenticatedUserId() ?? getCurrentUserId() ?? 0));
$canEditView = isActiveAccountOwnedByAuthenticatedUser();
// The account's tile size of before discussion #1881: where a browser that has
// stored nothing yet starts from (js/speed-dial.js keeps it from then on)
$legacyTileSize = (string)getSetting('speed_dial_tile_size', '');
$legacyTileSize = is_numeric($legacyTileSize) ? poznoteSpeedDialTileSize($legacyTileSize) : null;
$tileSize = $legacyTileSize ?? POZNOTE_SPEED_DIAL_TILE_DEFAULT;
$labelColors = poznoteSpeedDialNormalizeLabelColors((array)json_decode((string)getSetting('speed_dial_label_colors', '{}'), true));

// The view's own image, api_upload_background.php?scope=speed_dial. In the page
// rather than fetched, so that it is there from the first paint.
$backgroundUrl = null;
$backgroundUserId = (int)(getCurrentUser()['id'] ?? 0);
$backgroundSegment = getWorkspaceBackgroundSegment($workspace);
$backgroundPrefix = $boardKey !== '' ? 'speed-dial-' . $boardKey : 'speed-dial';
$backgroundFiles = glob(__DIR__ . '/../data/users/' . $backgroundUserId . '/backgrounds/' . $backgroundSegment . '/' . $backgroundPrefix . '.*');
if (!empty($backgroundFiles)) {
    $backgroundUrl = '/data/users/' . $backgroundUserId . '/backgrounds/' . rawurlencode($backgroundSegment) . '/' . basename($backgroundFiles[0]) . '?v=' . filemtime($backgroundFiles[0]);
}
$backgroundOpacity = max(5, min(100, (int)getSetting('speed_dial_background_opacity_' . $workspace . ($boardKey !== '' ? '_' . $boardKey : ''), 100)));

// The address of this speed dial as a start page, made absolute by js/speed-dial.js
$speedDialStartPath = 'speed_dial.php?workspace=' . rawurlencode($workspace)
    . (poznoteSpeedDialBoardName($board) !== null ? '&board=' . rawurlencode($board) : '')
    . '&focus=1';

$currentLang = getUserLanguage();
$cache_v = rawurlencode(poznoteBuildAssetCacheVersion(getAppVersion()));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars($currentLang, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" class="speed-dial-page">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title><?php echo getPageTitle(); ?></title>
	<meta name="color-scheme" content="dark light">
	<script src="js/theme-init.js?v=<?php echo $cache_v; ?>"></script>
	<script src="js/session-guard.js?v=<?php echo $cache_v; ?>"></script>
	<?php poznoteRenderStylesheets('speed_dial'); ?>
	<script src="js/theme-manager.js?v=<?php echo $cache_v; ?>"></script>
	<script src="<?php echo poznoteAsset('js/speed-dial.js'); ?>"></script>
	<?php // The view and the sizes this browser keeps, before the first paint ?>
	<script<?php echo poznoteScriptNonceAttribute(); ?>>window.speedDialApplyStoredDisplay(<?php echo json_encode(['legacyTileSize' => $legacyTileSize, 'tile' => [POZNOTE_SPEED_DIAL_TILE_MIN, POZNOTE_SPEED_DIAL_TILE_MAX, POZNOTE_SPEED_DIAL_TILE_DEFAULT, 10], 'icon' => [POZNOTE_SPEED_DIAL_LIST_ICON_MIN, POZNOTE_SPEED_DIAL_LIST_ICON_MAX, POZNOTE_SPEED_DIAL_LIST_ICON_DEFAULT, 2]]); ?>);</script>
	<script src="<?php echo poznoteAsset('js/search-toggle.js'); ?>"></script>
	<?php poznoteRenderBrandIcons(); ?>
	<?php poznoteRenderUiCustomizationBootstrap(); ?>
</head>
<body class="speed-dial-page has-icon-sidebar<?php echo $backgroundUrl !== null ? ' has-speed-dial-background' : ''; ?>" data-board="<?php echo htmlspecialchars($board, ENT_QUOTES, 'UTF-8'); ?>" data-board-key="<?php echo $boardKey; ?>" data-workspace="<?php echo htmlspecialchars($workspace, ENT_QUOTES, 'UTF-8'); ?>">
	<?php if ($backgroundUrl !== null): ?>
	<div class="speed-dial-background" style="background-image: url('<?php echo htmlspecialchars($backgroundUrl, ENT_QUOTES, 'UTF-8'); ?>'); opacity: <?php echo $backgroundOpacity / 100; ?>;"></div>
	<?php endif; ?>
	<?php
	$iconSidebarWorkspace = $workspace;
	include __DIR__ . '/../icon_sidebar.php';
	?>
	<div class="speed-dial-container">
		<h1 class="poznote-page-title"><span id="speedDialTitle" class="poznote-page-title-name"><i class="lucide lucide-zap"></i> <?php echo t_h('speed_dial.title', [], 'Speed dial'); ?></span> <?php echo poznoteRenderPageTitleWorkspace($workspace); ?></h1>

		<?php if (count($boards) > 1 || $canEditBoards): ?>
		<?php // One pill per speed dial once there are several. Right-click or a long press renames or deletes one. ?>
		<div id="speedDialBoards" class="speed-dial-boards"<?php echo $canEditBoards ? ' data-can-edit="1"' : ''; ?>
			data-txt-new-title="<?php echo t_h('speed_dial.new_modal_title', [], 'Create a new speed dial'); ?>"
			data-txt-placeholder="<?php echo t_h('speed_dial.name_placeholder', [], 'Speed dial name'); ?>"
			data-txt-create="<?php echo t_h('common.create', [], 'Create'); ?>"
			data-txt-cancel="<?php echo t_h('common.cancel', [], 'Cancel'); ?>"
			data-txt-rename="<?php echo t_h('common.rename', [], 'Rename'); ?>"
			data-txt-rename-title="<?php echo t_h('speed_dial.rename_title', [], 'Rename speed dial'); ?>"
			data-txt-delete="<?php echo t_h('common.delete', [], 'Delete'); ?>"
			data-txt-delete-confirm="<?php echo t_h('speed_dial.delete_confirm', [], 'Delete this speed dial? Its notes stay, they only lose its tag.'); ?>"
			data-txt-error="<?php echo t_h('speed_dial.board_error', [], 'Could not save the speed dial.'); ?>"
			data-txt-exists="<?php echo t_h('speed_dial.board_exists', [], 'A speed dial with this name already exists.'); ?>"
			data-txt-invalid="<?php echo t_h('speed_dial.board_invalid', [], 'This name cannot be used.'); ?>">
			<?php if (count($boards) > 1): ?>
			<nav id="speedDialSwitcher" class="speed-dial-switcher">
				<?php foreach ($boards as $candidate):
					$candidateName = poznoteSpeedDialBoardName($candidate) ?? t('speed_dial.default_name', [], 'Default');
					$candidateUrl = 'speed_dial.php?workspace=' . urlencode($workspace) . (poznoteSpeedDialBoardName($candidate) !== null ? '&board=' . urlencode($candidate) : '');
				?>
				<a class="speed-dial-board<?php echo $candidate === $board ? ' is-active' : ''; ?>" href="<?php echo htmlspecialchars($candidateUrl, ENT_QUOTES, 'UTF-8'); ?>"<?php if (poznoteSpeedDialBoardName($candidate) !== null): ?> data-tag="<?php echo htmlspecialchars($candidate, ENT_QUOTES, 'UTF-8'); ?>" data-name="<?php echo htmlspecialchars($candidateName, ENT_QUOTES, 'UTF-8'); ?>"<?php endif; ?>><?php echo htmlspecialchars($candidateName, ENT_QUOTES, 'UTF-8'); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php endif; ?>
		</div>
		<?php endif; ?>
		<?php ob_start(); ?>
		<?php // Tiles or list (discussion #1881): shows the other view, as the diary's button does ?>
		<?php // Kept in the browser, so offered to anyone looking (js/speed-dial.js sets the button to the view shown) ?>
		<?php if (!empty($items)):
			$viewLabelList = t_h('speed_dial.view_list', [], 'List view');
			$viewLabelTiles = t_h('speed_dial.view_tiles', [], 'Tile view');
		?><button type="button" id="speedDialViewBtn" class="pz-toolbar-btn" data-view="tiles" data-label-list="<?php echo $viewLabelList; ?>" data-label-tiles="<?php echo $viewLabelTiles; ?>" title="<?php echo $viewLabelList; ?>" aria-label="<?php echo $viewLabelList; ?>"><i class="lucide lucide-layout-list"></i></button><?php endif; ?>
		<?php // Groups only: collapse or expand all of them. Kept in the browser (js/speed-dial.js). ?>
		<?php if (array_filter($items, static fn($item) => isset($item['rows']))):
			$collapseAllLabel = t_h('speed_dial.collapse_all', [], 'Collapse all');
			$expandAllLabel = t_h('speed_dial.expand_all', [], 'Expand all');
		?><button type="button" id="speedDialCollapseAllBtn" class="pz-toolbar-btn" aria-expanded="true" data-label-collapse="<?php echo $collapseAllLabel; ?>" data-label-expand="<?php echo $expandAllLabel; ?>" title="<?php echo $collapseAllLabel; ?>" aria-label="<?php echo $collapseAllLabel; ?>"><i class="lucide lucide-chevron-up"></i></button><?php endif; ?>
		<?php // Created from the default speed dial only ?>
		<?php if ($canEditBoards && $boardKey === ''): ?><button type="button" id="speedDialNewBtn" class="pz-toolbar-btn" title="<?php echo t_h('speed_dial.new_button', [], 'New speed dial'); ?>" aria-label="<?php echo t_h('speed_dial.new_button', [], 'New speed dial'); ?>"><i class="lucide lucide-plus"></i></button><?php endif; ?>
		<?php // Kept in the browser, so offered to anyone looking ?>
		<?php if (!empty($items)): ?>
		<div id="speedDialSize" class="speed-dial-size">
			<?php
			// The size of the tiles, or in the list the size of its icons: one
			// button, the slider of the view shown (js/speed-dial.js)
			$tileSizeLabel = t_h('speed_dial.tile_size', [], 'Tile size');
			$listIconLabel = t_h('speed_dial.list_icon_size', [], 'Icon size');
			?>
			<button type="button" id="speedDialSizeBtn" class="pz-toolbar-btn" data-label-tiles="<?php echo $tileSizeLabel; ?>" data-label-list="<?php echo $listIconLabel; ?>" aria-haspopup="true" aria-expanded="false" aria-controls="speedDialSizePopover" title="<?php echo $tileSizeLabel; ?>" aria-label="<?php echo $tileSizeLabel; ?>">
				<i class="lucide lucide-zoom-in"></i>
			</button>
			<div id="speedDialSizePopover" class="speed-dial-size-popover" hidden>
				<div class="speed-dial-size-field" data-view="tiles">
					<label for="speedDialSizeInput"><?php echo $tileSizeLabel; ?>: <span class="speed-dial-size-value"><?php echo $tileSize; ?></span> px</label>
					<input type="range" id="speedDialSizeInput" min="<?php echo POZNOTE_SPEED_DIAL_TILE_MIN; ?>" max="<?php echo POZNOTE_SPEED_DIAL_TILE_MAX; ?>" step="10" value="<?php echo $tileSize; ?>" data-store="speed_dial_tile_size" data-var="--speed-dial-tile-width">
				</div>
				<div class="speed-dial-size-field" data-view="list" hidden>
					<label for="speedDialListIconInput"><?php echo $listIconLabel; ?>: <span class="speed-dial-size-value"><?php echo POZNOTE_SPEED_DIAL_LIST_ICON_DEFAULT; ?></span> px</label>
					<input type="range" id="speedDialListIconInput" min="<?php echo POZNOTE_SPEED_DIAL_LIST_ICON_MIN; ?>" max="<?php echo POZNOTE_SPEED_DIAL_LIST_ICON_MAX; ?>" step="2" value="<?php echo POZNOTE_SPEED_DIAL_LIST_ICON_DEFAULT; ?>" data-store="speed_dial_list_icon_size" data-var="--speed-dial-list-icon">
				</div>
			</div>
		</div>
		<?php endif; ?>
		<?php // What the page is and how to fill it, in a modal (js/speed-dial.js) ?>
		<button type="button" id="speedDialHelpBtn" class="pz-toolbar-btn" aria-haspopup="dialog" aria-controls="speedDialHelpModal" title="<?php echo t_h('speed_dial.help.button', [], 'How the speed dial works'); ?>" aria-label="<?php echo t_h('speed_dial.help.button', [], 'How the speed dial works'); ?>"><i class="lucide lucide-info"></i></button>
		<?php $toolbarButtons = trim((string)ob_get_clean()); ?>

		<?php if (empty($items)): ?>
		<?php if ($toolbarButtons !== ''): ?>
		<div class="speed-dial-toolbar is-empty"><div class="speed-dial-toolbar-actions"><?php echo $toolbarButtons; ?></div></div>
		<?php endif; ?>
		<div class="speed-dial-empty-help">
			<p class="speed-dial-empty-title"><?php echo t_h('speed_dial.empty', [], 'Your speed dial is empty.'); ?></p>
			<?php speedDialRenderHelp($board, $speedDialStartPath); ?>
		</div>
		<?php else: ?>
		<?php // The filter folds behind a magnifier, first on the row (js/search-toggle.js) ?>
		<div class="speed-dial-toolbar pz-search-row">
		<?php echo poznoteRenderSearchToggle('speedDialFilter', t('public.filter_placeholder', [], 'Filter by name or link...'), 'pz-toolbar-btn'); ?>
		<div id="speedDialFilter" class="home-search-container pz-search-collapsible is-search-collapsed">
			<div class="home-search-wrapper">
				<input type="text" id="speedDialFilterInput" class="home-search-input" placeholder="<?php echo t_h('public.filter_placeholder', [], 'Filter by name or link...'); ?>" autocomplete="off">
				<button type="button" id="speedDialFilterClear" class="home-search-clear" aria-label="<?php echo t_h('search.clear', [], 'Clear search'); ?>" title="<?php echo t_h('search.clear', [], 'Clear search'); ?>">
					<i class="lucide lucide-x"></i>
				</button>
			</div>
		</div>
		<div class="speed-dial-toolbar-actions">
		<?php echo $toolbarButtons; ?>
		</div>
		</div>
		<div id="speedDialGrid" class="speed-dial-grid"<?php if ($canEditView): ?>
			data-can-add="1"
			data-txt-add-title="<?php echo t_h('speed_dial.add_link.title', [], 'Add a link'); ?>"
			data-txt-add-url="<?php echo t_h('speed_dial.add_link.url', [], 'Address'); ?>"
			data-txt-add-name="<?php echo t_h('speed_dial.add_link.name', [], 'Name (optional)'); ?>"
			data-txt-add-confirm="<?php echo t_h('speed_dial.add_link.confirm', [], 'Add'); ?>"
			data-txt-add-cancel="<?php echo t_h('common.cancel', [], 'Cancel'); ?>"
			data-txt-add-invalid="<?php echo t_h('speed_dial.add_link.invalid', [], 'Enter a web address, such as https://example.com.'); ?>"
			data-txt-add-error="<?php echo t_h('speed_dial.add_link.error', [], 'Could not add the link.'); ?>"
			data-txt-icon-title="<?php echo t_h('speed_dial.icon.change', [], 'Change icon'); ?>"
			data-txt-icon-file="<?php echo t_h('speed_dial.icon.file', [], 'Choose a file'); ?>"
			data-txt-icon-paste="<?php echo t_h('speed_dial.icon.paste', [], 'or paste an image here'); ?>"
			data-txt-icon-attachments="<?php echo t_h('speed_dial.icon.attachments', [], 'Images attached to the note'); ?>"
			data-txt-icon-remove="<?php echo t_h('speed_dial.icon.remove', [], 'Remove icon'); ?>"
			data-txt-icon-save="<?php echo t_h('common.save', [], 'Save'); ?>"
			data-txt-icon-cancel="<?php echo t_h('common.cancel', [], 'Cancel'); ?>"
			data-txt-icon-invalid="<?php echo t_h('speed_dial.icon.invalid', [], 'This image cannot be shown.'); ?>"
			data-txt-icon-error="<?php echo t_h('speed_dial.icon.error', [], 'Could not change the icon.'); ?>"<?php endif; ?> data-label-colors="<?php echo htmlspecialchars((string)json_encode($labelColors, JSON_FORCE_OBJECT), ENT_QUOTES, 'UTF-8'); ?>" data-txt-reorder-error="<?php echo t_h('dashboard.reorder_error', [], 'Could not save the card order.'); ?>" data-txt-new-column="<?php echo t_h('speed_dial.new_column', [], 'New column'); ?>" data-txt-link-changed="<?php echo t_h('speed_dial.link_changed', [], 'The note has changed since the page was loaded. Reload the page and try again.'); ?>" data-max-columns="<?php echo POZNOTE_SPEED_DIAL_MAX_COLUMNS; ?>">
			<?php foreach ($items as $item):
				$noteUrl = htmlspecialchars($item['noteUrl'], ENT_QUOTES, 'UTF-8');
				$editLabel = t_h('speed_dial.edit_note', [], 'Open the note');
				$collapseLabel = t_h('speed_dial.collapse', [], 'Collapse');
				$splitOnLabel = t_h('speed_dial.split_group', [], 'Spread this group over the free columns');
				$splitOffLabel = t_h('speed_dial.unsplit_group', [], 'Show this group in one column');
				$expandLabel = t_h('speed_dial.expand', [], 'Expand');
				$editLink = '<a class="speed-dial-edit" draggable="false" href="' . $noteUrl . '" aria-label="' . $editLabel . '" title="' . $editLabel . '"><i class="lucide lucide-pencil"></i></a>';
			?>
			<?php if (isset($item['rows'])):
				$heading = htmlspecialchars($item['heading'], ENT_QUOTES, 'UTF-8');
				$labelColor = poznoteIconColorCss($labelColors[$item['id']] ?? '');
			?>
			<div class="speed-dial-item speed-dial-group" data-note-id="<?php echo (int)$item['id']; ?>" data-column="<?php echo (int)$item['column']; ?>" data-filter="<?php echo $heading; ?>">
				<div class="speed-dial-group-title"><button type="button" class="speed-dial-collapse" draggable="false" aria-expanded="true" data-label-collapse="<?php echo $collapseLabel; ?>" data-label-expand="<?php echo $expandLabel; ?>" title="<?php echo $collapseLabel; ?>" aria-label="<?php echo $collapseLabel; ?>"><i class="lucide lucide-chevron-down"></i></button><a class="speed-dial-group-name" draggable="false" href="<?php echo $noteUrl; ?>"<?php if ($labelColor !== ''): ?> style="--speed-dial-label-color: <?php echo htmlspecialchars($labelColor, ENT_QUOTES, 'UTF-8'); ?>"<?php endif; ?>><?php echo $heading; ?></a><span class="speed-dial-group-actions"><?php if ($canEditView):
					$addLabel = t_h('speed_dial.add_link.button', ['name' => $item['heading']], 'Add a link to {{name}}');
				?><button type="button" class="speed-dial-add" draggable="false" title="<?php echo $addLabel; ?>" aria-label="<?php echo $addLabel; ?>"><i class="lucide lucide-plus"></i></button><?php endif;
				// Spreads this group over the free columns of the list when it is taller than the window (js/speed-dial.js, kept in this browser)
				?><button type="button" class="speed-dial-split" draggable="false" aria-pressed="false" hidden data-label-on="<?php echo $splitOnLabel; ?>" data-label-off="<?php echo $splitOffLabel; ?>" title="<?php echo $splitOnLabel; ?>" aria-label="<?php echo $splitOnLabel; ?>"><i class="lucide lucide-columns-2"></i></button></span></div>
				<?php foreach ($item['rows'] as $rowIndex => $row): ?>
				<?php if ($rowIndex > 0): ?><hr class="speed-dial-group-rule"><?php endif; ?>
				<?php if (!empty($row)): ?>
				<div class="speed-dial-group-row">
					<?php foreach ($row as $tile): ?>
					<div class="speed-dial-tile" data-filter="<?php echo htmlspecialchars($tile['label'] . ' ' . $tile['link'], ENT_QUOTES, 'UTF-8'); ?>"<?php if ($canEditView && $tile['line'] !== null): ?> data-line="<?php echo (int)$tile['line']; ?>"<?php if ($tile['movable']): ?> data-movable="1"<?php endif; if ($tile['ownIcon']): ?> data-own-icon="1"<?php endif; endif; ?>>
						<?php speedDialRenderLink($tile, $item['noteUrl']); ?>
					</div>
					<?php endforeach; ?>
				</div>
				<?php endif; ?>
				<?php endforeach; ?>
			</div>
			<?php else: $tile = $item['tile']; ?>
			<div class="speed-dial-item speed-dial-tile" data-note-id="<?php echo (int)$item['id']; ?>" data-column="<?php echo (int)$item['column']; ?>" data-filter="<?php echo htmlspecialchars($tile['label'] . ' ' . $tile['link'], ENT_QUOTES, 'UTF-8'); ?>"<?php if ($canEditView && $tile['line'] !== null): ?> data-line="<?php echo (int)$tile['line']; ?>"<?php if ($tile['ownIcon']): ?> data-own-icon="1"<?php endif; endif; ?>>
				<?php speedDialRenderLink($tile, $item['noteUrl']); ?>
				<?php if ($tile['link'] !== null) echo $editLink; ?>
			</div>
			<?php endif; ?>
			<?php endforeach; ?>
		</div>
		<?php // The view this browser keeps, on the grid and the buttons before the first paint ?>
		<script<?php echo poznoteScriptNonceAttribute(); ?>>window.speedDialSyncDisplay();</script>
		<p id="speedDialNoResults" class="speed-dial-empty" hidden><?php echo t_h('public.no_filter_results', [], 'No items match your search.'); ?></p>
		<?php // Right click on a label. Under the id of the note title's menu for its look (css/notes/title-menu.css). ?>
		<div id="noteTitleMenu" role="dialog" aria-label="<?php echo t_h('speed_dial.label_color', [], 'Label color'); ?>" hidden>
			<div class="note-title-menu-label"><?php echo t_h('speed_dial.label_color', [], 'Label color'); ?></div>
			<div class="note-title-menu-swatches">
				<button type="button" class="note-title-menu-swatch is-default" data-color="" title="<?php echo t_h('colors.default', [], 'Default'); ?>" aria-label="<?php echo t_h('colors.default', [], 'Default'); ?>"></button>
				<?php foreach (poznoteColorPalette() as $colorId => $color):
					$colorName = htmlspecialchars(poznoteColorPaletteName($colorId), ENT_QUOTES, 'UTF-8');
				?>
				<button type="button" class="note-title-menu-swatch" data-color="<?php echo $color['hex']; ?>" style="background-color: <?php echo htmlspecialchars(poznoteIconColorCss($color['hex']), ENT_QUOTES, 'UTF-8'); ?>" title="<?php echo $colorName; ?>" aria-label="<?php echo $colorName; ?>"></button>
				<?php endforeach; ?>
			</div>
			<?php // The rows of the labels in Element visibility (js/speed-dial.js) ?>
			<div class="note-title-menu-separator"></div>
			<button type="button" class="note-title-menu-item" data-speed-dial-visibility><i class="lucide lucide-eye-off"></i><span><?php echo t_h('modals.ui_customization.panel_title', [], 'Element visibility'); ?></span></button>
		</div>
		<?php endif; ?>
	</div>

	<?php
	// Contextual UI Customization: floating button + docked column listing the
	// hideable elements of this page (see ui_customization_panel.php)
	$uiCustomizationPanelPage = 'speed-dial';
	include __DIR__ . '/../ui_customization_panel.php';
	?>
	<?php include __DIR__ . '/../modals/background_image_modal.php'; ?>

	<div id="speedDialHelpModal" class="modal speed-dial-help-modal" role="dialog" aria-modal="true" aria-labelledby="speedDialHelpTitle">
		<div class="modal-content">
			<h3 id="speedDialHelpTitle"><?php echo t_h('speed_dial.help.title', [], 'How the speed dial works'); ?></h3>
			<?php // Scrolls on its own: the title and Close stay on screen ?>
			<div class="speed-dial-help-body">
			<?php speedDialRenderHelp($board, $speedDialStartPath); ?>
			</div>
			<div class="modal-buttons">
				<button type="button" class="btn-cancel" id="speedDialHelpClose"><?php echo t_h('common.close', [], 'Close'); ?></button>
			</div>
		</div>
	</div>

	<script src="js/globals.js?v=<?php echo $cache_v; ?>"></script>
	<script src="js/navigation.js?v=<?php echo $cache_v; ?>"></script>
	<script src="js/color-palette.js?v=<?php echo $cache_v; ?>"></script>
	<script src="js/request-errors.js?v=<?php echo $cache_v; ?>"></script>
	<script src="js/modal-alerts.js?v=<?php echo $cache_v; ?>"></script>
	<script src="<?php echo poznoteAsset('js/icon-sidebar-toggle.js'); ?>"></script>
	<script src="<?php echo poznoteAsset('js/workspace-background.js'); ?>"></script>
	<script src="<?php echo poznoteAsset('js/ui-customization.js'); ?>"></script>
	<script src="<?php echo poznoteAsset('js/ui-customization-panel.js'); ?>"></script>
	<script src="<?php echo poznoteAsset('js/speed-dial-icon.js'); ?>"></script>
	<script src="<?php echo poznoteAsset('js/hide-element-menu.js'); ?>"></script>
</body>
</html>
