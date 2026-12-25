<?php
/*
 * Messages written without a connection: the page keeps them and sends them later, maybe more than once
 * (the answer was lost). CLIENT_ID is given by the page, the same message is accepted once.
 */

// A send that has not finished in this time was interrupted
define('MESSAGES_SENT_BUSY', 120);

function messagesSentReady()
{
    static $ready = false;
    if (!$ready) {
        $ready = (bool)SQLSelectOne("SHOW TABLES LIKE 'messages_sent'");
    }
    return $ready;
}

// new - send it, busy - another request is sending it now, done - it was sent before
function messagesSentClaim($client_id)
{
    if (!preg_match('/^[0-9a-f]{32}$/', $client_id)) {
        return 'new';
    }
    if (!messagesSentReady()) {
        SQLExec("CREATE TABLE IF NOT EXISTS messages_sent (ID int(10) unsigned NOT NULL auto_increment, CLIENT_ID varchar(32) NOT NULL DEFAULT '',"
            . " DONE int(3) NOT NULL DEFAULT '0', ADDED int(10) NOT NULL DEFAULT '0', PRIMARY KEY (ID), KEY CLIENT_ID (CLIENT_ID))");
    }
    $lock = SQLSelectOne("SELECT GET_LOCK('app_messages_$client_id', 5) AS OK");
    if (empty($lock['OK'])) {
        return 'busy';
    }
    $row = SQLSelectOne("SELECT * FROM messages_sent WHERE CLIENT_ID='$client_id'");
    $state = 'new';
    if (!empty($row['DONE'])) {
        $state = 'done';
    } elseif (!empty($row['ID']) && (int)$row['ADDED'] > time() - MESSAGES_SENT_BUSY) {
        $state = 'busy';
    } elseif (!empty($row['ID'])) {
        SQLExec("UPDATE messages_sent SET ADDED=" . time() . " WHERE ID=" . (int)$row['ID']);
    } else {
        $row = array('CLIENT_ID' => $client_id, 'DONE' => 0, 'ADDED' => time());
        SQLInsert('messages_sent', $row);
    }
    SQLSelectOne("SELECT RELEASE_LOCK('app_messages_$client_id') AS OK");
    return $state;
}

function messagesSentFinish($client_id, $sent)
{
    if (preg_match('/^[0-9a-f]{32}$/', $client_id)) {
        SQLExec($sent ? "UPDATE messages_sent SET DONE=1 WHERE CLIENT_ID='$client_id'" : "DELETE FROM messages_sent WHERE CLIENT_ID='$client_id' AND DONE=0");
    }
}

function messagesSentCleanup()
{
    if (messagesSentReady()) {
        SQLExec("DELETE FROM messages_sent WHERE ADDED<" . (time() - 90 * 86400));
    }
}
