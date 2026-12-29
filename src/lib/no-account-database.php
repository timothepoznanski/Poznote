<?php
/**
 * The database of a request that has no account.
 *
 * db_connect.php opens the database of the signed-in account, or of the
 * account a share link belongs to. A request with neither (a share link that
 * is wrong or gone, an attachment asked for by a stranger) used to get the
 * first account's database, and only the checks further on kept its notes
 * from the caller. It gets this one instead: in memory, empty and read-only,
 * so that a check that is missing or wrong finds nothing to give away.
 *
 * It has the tables a share is looked up in, so those pages still answer
 * "not found" on their own. A query on anything else fails, on purpose.
 */

/**
 * @param string $language Language of the message the visitor is about to read.
 */
function poznoteOpenNoAccountDatabase(string $language = 'en'): PDO
{
    $con = new Pdo\Sqlite('sqlite::memory:');
    $con->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $con->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)');
    $con->exec('CREATE TABLE shared_notes (note_id INTEGER, token TEXT, created TEXT, theme TEXT, indexable INTEGER,
        password TEXT, access_mode TEXT, allowed_users TEXT, disabled INTEGER, password_exempt INTEGER)');
    $con->exec('CREATE TABLE shared_folders (folder_id INTEGER, token TEXT, created TEXT, theme TEXT, indexable INTEGER,
        password TEXT, access_mode TEXT, allowed_users TEXT, disabled INTEGER)');

    $stmt = $con->prepare("INSERT INTO settings (key, value) VALUES ('language', ?)");
    $stmt->execute([$language]);

    $con->exec('PRAGMA query_only = ON');
    return $con;
}
