<?php
/**
 * Which API requests run on the data of a share link's owner?
 *
 * Each account has its own database, and db_connect.php opens the one of the
 * signed-in account. The routes a share link gives access to are the
 * exception: they open the database of the account that owns the token,
 * whoever is signed in, and their controller then checks what that token
 * shares.
 *
 * No other route checks the token, so on any other route it must not choose
 * the database: the caller would work on the owner's whole account. That is
 * why only the path is looked at, from its first character to its last, and
 * never the query string, which the caller fills in freely.
 */

/**
 * @param string $method The HTTP method.
 * @param string $requestUri Typically $_SERVER['REQUEST_URI'], query included.
 * @return bool True for /api/v1/public/... and for the download of one
 *         attachment, the only routes whose controller validates the token.
 */
function poznoteIsShareTokenApiRoute(string $method, string $requestUri): bool
{
    $path = (string)parse_url($requestUri, PHP_URL_PATH);

    if (strpos($path, '/api/v1/public/') === 0) {
        return true;
    }

    // GET /notes/{noteId}/attachments/{attachmentId}, with or without the
    // trailing slash the router ignores. The list of a note's attachments, the
    // deletion and the move are for the account itself.
    return $method === 'GET'
        && preg_match('#^/api/v1/notes/\d+/attachments/[^/]+/*$#', $path) === 1;
}
