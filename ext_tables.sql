CREATE TABLE tx_siteforms_submission (
	form_identifier varchar(255) DEFAULT '' NOT NULL,

	KEY site_form (pid, form_identifier, crdate),
	KEY site_age (pid, crdate)
);
