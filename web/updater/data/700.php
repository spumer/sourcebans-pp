<?php

$auth = [
    'auth.maxlife' => 1440,
    'auth.maxlife.remember' => 10080,
    'auth.maxlife.steam' => 10080
];

foreach ($auth as $setting => $value) {
    $this->dbs->query("INSERT IGNORE INTO `:prefix_settings` (`setting`, `value`) VALUES (:setting, :value)");
    $this->dbs->bind(':setting', $setting);
    $this->dbs->bind(':value', $value);
    $this->dbs->execute();
}

// DB_CHARSET sits in a DDL "DEFAULT CHARSET=" position, where MySQL/MariaDB
// reject a bound parameter — and Database::query() only substitutes :prefix,
// never :charset. Under native prepares (PDO::ATTR_EMULATE_PREPARES=false) the
// old ":charset" placeholder reached the server verbatim and threw a fatal
// PDOException, stalling the whole updater at version 700. Inline the charset
// as a validated literal instead. (fail-fast: reject anything but a bare
// charset identifier before it touches a DDL statement.)
$charset = DB_CHARSET;
if (!preg_match('/^[A-Za-z0-9_]+$/', $charset)) {
    throw new \RuntimeException(
        "Migration 700 aborted: DB_CHARSET '" . $charset . "' is not a valid charset identifier ([A-Za-z0-9_]+)."
    );
}

$this->dbs->query(
    "CREATE TABLE IF NOT EXISTS `:prefix_login_tokens` (
        `jti` varchar(16) NOT NULL,
        `secret` varchar(64) NOT NULL,
        `lastAccessed` int(11) NOT NULL,
        PRIMARY KEY (`jti`),
        UNIQUE KEY `secret` (`secret`)
    ) ENGINE=InnoDB DEFAULT CHARSET=" . $charset . ";"
);

return $this->dbs->execute();
