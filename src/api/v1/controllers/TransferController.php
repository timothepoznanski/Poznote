<?php
/**
 * Transfer Controller
 *
 *   POST /api/v1/notes/{id}/transfer    {"user_id": 12 | "username": "alice", "mode": "move"|"copy"}
 *   POST /api/v1/folders/{id}/transfer  {"user_id": 12 | "username": "alice", "mode": "move"|"copy"}
 *
 * Sends a note, or a folder with its subfolders and notes, to another active
 * account of the instance (lib/account-transfer.php). "move" puts the
 * original in the sender's trash once the recipient has the copy, "copy"
 * leaves it where it is.
 *
 * Only the owner of the account may send its notes away: not from an account
 * opened through "Note access", not from a workspace shared with this login.
 * An administrator names the recipient by id or username, may move or copy,
 * and is told whether it arrived. Anyone else names it by username, can only
 * send a copy, and gets the same answer whether the account exists or not.
 */
require_once __DIR__ . '/../../../users/db_master.php';
require_once __DIR__ . '/../../../users/UserDataManager.php';
require_once __DIR__ . '/../../../storage/AttachmentStorage.php';
require_once __DIR__ . '/../../../lib/account-transfer.php';
require_once __DIR__ . '/../../../ActivityLog.php';

class TransferController
{
    private PDO $con;

    public function __construct(PDO $con)
    {
        $this->con = $con;
    }

    public function transfer(string $kind, string $id): void
    {
        if (!ctype_digit($id)) {
            apiFail('Invalid id', 400);
            return;
        }

        $refusal = poznoteTransferRefusal();
        if ($refusal !== null) {
            apiSendJson(['success' => false, 'error' => $refusal['error'], 'code' => $refusal['code']], $refusal['status']);
            return;
        }

        $input = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        // The recipient: an account id (what the administrators' list holds)
        // or a username (what everyone else types)
        $recipient = [];
        $userId = $input['user_id'] ?? null;
        if (is_int($userId) || (is_string($userId) && ctype_digit($userId))) {
            $recipient['id'] = (int)$userId;
        } elseif (isset($input['username']) && is_string($input['username'])) {
            $recipient['username'] = mb_substr($input['username'], 0, 255);
        } else {
            apiSendJson(['success' => false, 'error' => 'user_id or username is required', 'code' => 'invalid_recipient'], 400);
            return;
        }

        $reveal = poznoteTransferRevealsRecipients();
        // An administrator moves by default; anyone else can only send a copy
        $mode = isset($input['mode']) ? (string)$input['mode'] : ($reveal ? 'move' : 'copy');

        $result = poznoteTransferToAccount(
            $this->con,
            (int)(getCurrentUserId() ?? 0),
            $recipient,
            $kind,
            (int)$id,
            $mode,
            (int)(getAuthenticatedUserId() ?? getCurrentUserId() ?? 0),
            $reveal
        );
        apiSendJson($result['body'], $result['status']);
    }
}

