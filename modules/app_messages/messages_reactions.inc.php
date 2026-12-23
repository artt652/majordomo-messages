<?php
/*
 * Reactions to messages: one per person, as in Telegram.
 * messages_reactions: TARGET - messages_history.SEND_ID (idN for old rows without it) or shout:ID,
 * WHO - user:ID or terminal:ID, EMOJI - JSON (tables may be 3-byte utf8).
 */

// Only these can be set by a bot (Bot API, ReactionTypeEmoji), the first ones are offered at once
function messagesReactionList()
{
    return explode(' ', '👍 ❤ 🔥 🤣 🎉 😢 👎 🥰 👏 😁 🤔 🤯 😱 🤬 🤩 🤮 💩 🙏 👌 🕊 🤡 🥱 🥴 😍 🐳 ❤‍🔥 🌚 🌭 💯 ⚡ 🍌 🏆 💔 🤨 😐 🍓 🍾 💋 🖕 😈 😴 😭 🤓 👻'
        . ' 👨‍💻 👀 🎃 🙈 😇 😨 🤝 ✍ 🤗 🫡 🎅 🎄 ☃ 💅 🤪 🗿 🆒 💘 🙉 🦄 😘 💊 🙊 😎 👾 🤷‍♂ 🤷 🤷‍♀ 😡');
}

// The table and columns appear after dbInstall()
function messagesReactionsReady()
{
    static $ready = false;
    if (!$ready) {
        $ready = SQLSelectOne("SHOW TABLES LIKE 'messages_reactions'") && SQLSelectOne("SHOW COLUMNS FROM messages_telegram_map LIKE 'TARGET'")
            && SQLSelectOne("SHOW COLUMNS FROM messages_telegram_queue LIKE 'REACTION'");
    }
    return $ready;
}

function messagesReactionTarget($row)
{
    return (isset($row['SEND_ID']) && $row['SEND_ID'] != '') ? $row['SEND_ID'] : 'id' . (int)$row['ID'];
}

function messagesReactionTargetValid($target)
{
    return (bool)preg_match('/^([0-9a-f]{32}|(id|shout:)\d+)$/', (string)$target);
}

// Set the reaction of $who (user:ID, terminal:ID); an empty $emoji removes it. The caller checks access to the message
function messagesReactionSet($target, $who, $emoji)
{
    $emoji = str_replace("\xEF\xB8\x8F", '', (string)$emoji); // Telegram has no variation selectors
    if (!messagesReactionsReady() || !messagesReactionTargetValid($target) || !preg_match('/^(user|terminal):\d+$/', $who)
        || ($emoji != '' && !in_array($emoji, messagesReactionList(), true))) {
        return false;
    }
    SQLExec("DELETE FROM messages_reactions WHERE TARGET='" . DBSafe($target) . "' AND WHO='" . DBSafe($who) . "'");
    if ($emoji != '') {
        $rec = array('TARGET' => $target, 'WHO' => $who, 'EMOJI' => json_encode($emoji), 'ADDED' => time());
        SQLInsert('messages_reactions', $rec);
    }
    messagesTelegramReactionQueue($target, $who);
    // open pages of everyone who has the message
    $keys = array();
    $where = messagesReactionWhere($target);
    if ($where != '') {
        $rows = SQLSelect("SELECT m.FROM_USER, m.TO_USER, f.NAME AS FROM_TERMINAL, t.NAME AS TO_TERMINAL FROM messages_history m"
            . " LEFT JOIN terminals f ON f.ID=m.FROM_ID LEFT JOIN terminals t ON t.ID=m.TO_ID WHERE $where");
        foreach ($rows as $row) {
            $keys[] = (int)$row['FROM_USER'] ? 'user:' . (int)$row['FROM_USER'] : (string)$row['FROM_TERMINAL'];
            $keys[] = (int)$row['TO_USER'] ? 'user:' . (int)$row['TO_USER'] : (string)$row['TO_TERMINAL'];
        }
    }
    $keys = array_values(array_unique(array_filter($keys, 'strlen')));
    if (count($keys)) {
        messagesNotify('', $keys);
    }
    return true;
}

// Rows of messages_history (alias m) of the target; empty - a message of the MajorDoMo chat
function messagesReactionWhere($target)
{
    if (strpos($target, 'shout:') === 0) {
        return '';
    }
    return (strpos($target, 'id') === 0) ? 'm.ID=' . (int)substr($target, 2) : "m.SEND_ID='" . DBSafe($target) . "'";
}

// target => array(array('who', 'emoji'), ...), older first
function messagesReactionsGet($targets)
{
    $result = array();
    if (!messagesReactionsReady()) {
        return $result;
    }
    foreach (array_chunk(array_values(array_unique(array_filter($targets, 'messagesReactionTargetValid'))), 500) as $part) {
        foreach (SQLSelect("SELECT TARGET, WHO, EMOJI FROM messages_reactions WHERE TARGET IN ('" . implode("','", $part) . "') ORDER BY ADDED, ID") as $row) {
            $emoji = json_decode((string)$row['EMOJI'], true);
            if (is_string($emoji) && $emoji != '') {
                $result[$row['TARGET']][] = array('who' => $row['WHO'], 'emoji' => $emoji);
            }
        }
    }
    return $result;
}

// Daily: reactions to deleted messages
function messagesReactionsCleanup()
{
    if (messagesReactionsReady()) {
        SQLExec("DELETE FROM messages_reactions WHERE (TARGET LIKE 'shout:%' AND SUBSTRING(TARGET, 7) NOT IN (SELECT ID FROM shouts))"
            . " OR (TARGET LIKE 'id%' AND SUBSTRING(TARGET, 3) NOT IN (SELECT ID FROM messages_history))"
            . " OR (TARGET NOT LIKE 'shout:%' AND TARGET NOT LIKE 'id%' AND TARGET NOT IN (SELECT SEND_ID FROM messages_history))");
    }
}
