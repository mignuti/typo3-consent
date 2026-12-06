#
# Consent proof (see README, "Consent log"): one row per decision. No IP address, no user agent.
# prev_hash / entry_hash: hash chain for tamper evidence (Classes/Log/LogRepository.php).
#
CREATE TABLE tx_mignuticonsent_log (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	site varchar(64) DEFAULT '' NOT NULL,
	consent_id char(32) DEFAULT '' NOT NULL,
	config_version varchar(20) DEFAULT '' NOT NULL,
	preferences tinyint(1) unsigned DEFAULT '0' NOT NULL,
	statistics tinyint(1) unsigned DEFAULT '0' NOT NULL,
	marketing tinyint(1) unsigned DEFAULT '0' NOT NULL,
	action varchar(16) DEFAULT '' NOT NULL,
	language varchar(8) DEFAULT '' NOT NULL,
	page varchar(255) DEFAULT '' NOT NULL,
	prev_hash char(64) DEFAULT '' NOT NULL,
	entry_hash char(64) DEFAULT '' NOT NULL,

	PRIMARY KEY (uid),
	KEY crdate (crdate),
	KEY consent (consent_id)
);

#
# Unclassified cookies / storage keys reported by browsers (see README "Unclassified cookies"): only the NAME,
# its type (c = cookie, l = localStorage, s = sessionStorage), first/last report and a counter. No values, no IP.
# status: 0 = new, 1 = assigned to a service (service = catalog key or c_<own service>), 2 = ignored.
#
CREATE TABLE tx_mignuticonsent_unclassified (
	uid int(11) unsigned NOT NULL auto_increment,
	site varchar(64) DEFAULT '' NOT NULL,
	name varchar(100) DEFAULT '' NOT NULL,
	type char(1) DEFAULT 'c' NOT NULL,
	first_seen int(11) unsigned DEFAULT '0' NOT NULL,
	last_seen int(11) unsigned DEFAULT '0' NOT NULL,
	hits int(11) unsigned DEFAULT '0' NOT NULL,
	status tinyint(1) unsigned DEFAULT '0' NOT NULL,
	service varchar(64) DEFAULT '' NOT NULL,

	PRIMARY KEY (uid),
	KEY site_name (site,name)
);
