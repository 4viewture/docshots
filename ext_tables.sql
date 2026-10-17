CREATE TABLE tt_content (
	tx_docshots_key varchar(255) DEFAULT '' NOT NULL,
	tx_docshots_hash varchar(32) DEFAULT '' NOT NULL,
	KEY docshots_key (tx_docshots_key)
);

CREATE TABLE pages (
	tx_docshots_key varchar(255) DEFAULT '' NOT NULL,
	KEY docshots_key (tx_docshots_key)
);
