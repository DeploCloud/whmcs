-- The tables of WHMCS that a service, its order and our module touch: spec/lifecycle.md, section 7.

-- L111
CREATE TABLE tblhosting (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `userid` int NOT NULL DEFAULT 0, `orderid` int NOT NULL DEFAULT 0,
    `packageid` int NOT NULL DEFAULT 0, `server` int NOT NULL DEFAULT 0, `regdate` date NOT NULL DEFAULT '0000-00-00', `domain` text NOT NULL,
    `paymentmethod` text NOT NULL, `qty` int unsigned NOT NULL DEFAULT 1, `firstpaymentamount` decimal(16,2) NOT NULL DEFAULT '0.00',
    `amount` decimal(16,2) NOT NULL DEFAULT '0.00', `billingcycle` text NOT NULL, `nextduedate` date NULL,
    `nextinvoicedate` date NOT NULL DEFAULT '0000-00-00', `termination_date` date NOT NULL DEFAULT '0000-00-00',
    `completed_date` date NOT NULL DEFAULT '0000-00-00',
    `domainstatus` enum('Pending','Active','Suspended','Terminated','Cancelled','Fraud','Completed') NOT NULL DEFAULT 'Pending',
    `username` text NOT NULL, `password` text NOT NULL, `notes` text NOT NULL, `subscriptionid` text NOT NULL, `promoid` int NOT NULL DEFAULT 0,
    `promocount` int NULL, `suspendreason` text NOT NULL, `overideautosuspend` int NOT NULL DEFAULT 0,
    `overidesuspenduntil` date NOT NULL DEFAULT '0000-00-00', `dedicatedip` text NOT NULL, `assignedips` text NOT NULL, `ns1` text NOT NULL,
    `ns2` text NOT NULL, `diskusage` int NOT NULL DEFAULT 0, `disklimit` int NOT NULL DEFAULT 0, `bwusage` int NOT NULL DEFAULT 0,
    `bwlimit` int NOT NULL DEFAULT 0, `lastupdate` datetime NOT NULL DEFAULT '0000-00-00 00:00:00'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L112
CREATE TABLE tblclients (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `uuid` varchar(255) NOT NULL DEFAULT '', `firstname` text NOT NULL,
    `lastname` text NOT NULL, `companyname` text NOT NULL, `email` text NOT NULL, `address1` text NOT NULL, `address2` text NOT NULL,
    `city` text NOT NULL, `state` text NOT NULL, `postcode` text NOT NULL, `country` text NOT NULL, `phonenumber` text NOT NULL,
    `tax_id` varchar(128) NOT NULL DEFAULT '', `password` text NOT NULL, `authmodule` text NOT NULL, `authdata` text NOT NULL,
    `currency` int NOT NULL DEFAULT 0, `defaultgateway` text NOT NULL, `credit` decimal(16,2) NOT NULL DEFAULT '0.00',
    `taxexempt` int NOT NULL DEFAULT 0, `latefeeoveride` int NOT NULL DEFAULT 0, `overideduenotices` int NOT NULL DEFAULT 0,
    `separateinvoices` int NOT NULL DEFAULT 0, `disableautocc` int NOT NULL DEFAULT 0, `datecreated` date NOT NULL DEFAULT '0000-00-00',
    `notes` text NOT NULL, `billingcid` int NOT NULL DEFAULT 0, `securityqid` int NOT NULL DEFAULT 0, `securityqans` text NOT NULL,
    `groupid` int NOT NULL DEFAULT 0, `lastlogin` datetime NULL, `ip` text NOT NULL, `host` text NOT NULL,
    `status` enum('Active','Inactive','Closed') NOT NULL DEFAULT 'Active', `language` text NOT NULL, `pwresetkey` text NOT NULL,
    `emailoptout` int NOT NULL DEFAULT 0, `marketing_emails_opt_in` int NOT NULL DEFAULT 0, `overrideautoclose` int NOT NULL DEFAULT 0,
    `allow_sso` tinyint NOT NULL DEFAULT 1, `email_verified` int NOT NULL DEFAULT 0, `email_preferences` text NULL,
    `pwresetexpiry` datetime NOT NULL DEFAULT '0000-00-00 00:00:00'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L113
CREATE TABLE tblservers (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `name` text NOT NULL, `ipaddress` text NOT NULL, `assignedips` text NOT NULL,
    `hostname` text NOT NULL, `monthlycost` decimal(16,2) NOT NULL DEFAULT '0.00', `noc` text NOT NULL, `statusaddress` text NOT NULL,
    `nameserver1` text NOT NULL, `nameserver1ip` text NOT NULL, `nameserver2` text NOT NULL, `nameserver2ip` text NOT NULL,
    `nameserver3` text NOT NULL, `nameserver3ip` text NOT NULL, `nameserver4` text NOT NULL, `nameserver4ip` text NOT NULL,
    `nameserver5` text NOT NULL, `nameserver5ip` text NOT NULL, `maxaccounts` int NOT NULL DEFAULT 0, `type` text NOT NULL, `username` text NOT NULL,
    `password` text NOT NULL, `accesshash` text NOT NULL, `secure` text NOT NULL, `port` int NULL, `active` int NOT NULL DEFAULT 0,
    `disabled` int NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L114
CREATE TABLE tblservergroups (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `name` text NOT NULL, `filltype` int NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L115
CREATE TABLE tblservergroupsrel (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `groupid` int NOT NULL DEFAULT 0, `serverid` int NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L116
CREATE TABLE tblproducts (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `type` text NOT NULL, `gid` int NOT NULL DEFAULT 0, `name` text NOT NULL,
    `slug` varchar(128) NOT NULL DEFAULT '', `description` text NOT NULL, `hidden` int NOT NULL DEFAULT 0, `showdomainoptions` int NOT NULL DEFAULT 0,
    `welcomeemail` int NOT NULL DEFAULT 0, `stockcontrol` int NOT NULL DEFAULT 0, `qty` int NOT NULL DEFAULT 0,
    `proratabilling` int NOT NULL DEFAULT 0, `proratadate` int NOT NULL DEFAULT 0, `proratachargenextmonth` int NOT NULL DEFAULT 0,
    `paytype` text NOT NULL, `allowqty` int NOT NULL DEFAULT 0, `subdomain` text NOT NULL, `autosetup` text NOT NULL, `servertype` text NOT NULL,
    `servergroup` int NOT NULL DEFAULT 0, `configoption1` text NOT NULL, `configoption2` text NOT NULL, `configoption3` text NOT NULL,
    `configoption4` text NOT NULL, `configoption5` text NOT NULL, `configoption6` text NOT NULL, `configoption7` text NOT NULL,
    `configoption8` text NOT NULL, `configoption9` text NOT NULL, `configoption10` text NOT NULL, `configoption11` text NOT NULL,
    `configoption12` text NOT NULL, `configoption13` text NOT NULL, `configoption14` text NOT NULL, `configoption15` text NOT NULL,
    `configoption16` text NOT NULL, `configoption17` text NOT NULL, `configoption18` text NOT NULL, `configoption19` text NOT NULL,
    `configoption20` text NOT NULL, `configoption21` text NOT NULL, `configoption22` text NOT NULL, `configoption23` text NOT NULL,
    `configoption24` text NOT NULL, `freedomain` text NOT NULL, `freedomainpaymentterms` text NOT NULL, `freedomaintlds` text NOT NULL,
    `recurringcycles` int NOT NULL DEFAULT 0, `autoterminatedays` int NOT NULL DEFAULT 0, `autoterminateemail` int NOT NULL DEFAULT 0,
    `configoptionsupgrade` int NOT NULL DEFAULT 0, `billingcycleupgrade` text NOT NULL, `upgradeemail` int NOT NULL DEFAULT 0,
    `overagesenabled` varchar(10) NOT NULL DEFAULT '', `overagesdisklimit` int NOT NULL DEFAULT 0, `overagesbwlimit` int NOT NULL DEFAULT 0,
    `overagesdiskprice` decimal(6,4) NOT NULL DEFAULT '0.0000', `overagesbwprice` decimal(6,4) NOT NULL DEFAULT '0.0000',
    `tax` int NOT NULL DEFAULT 0, `affiliateonetime` int NOT NULL DEFAULT 0, `affiliatepaytype` text NOT NULL,
    `affiliatepayamount` decimal(16,2) NOT NULL DEFAULT '0.00', `order` int NOT NULL DEFAULT 0, `retired` int NOT NULL DEFAULT 0,
    `is_featured` int NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L117
CREATE TABLE tblproductconfiggroups (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `name` text NOT NULL, `description` text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L118
CREATE TABLE tblproductconfiglinks (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `gid` int NOT NULL DEFAULT 0, `pid` int NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L119
CREATE TABLE tblproductconfigoptions (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `gid` int NOT NULL DEFAULT 0, `optionname` text NOT NULL, `optiontype` text NOT NULL,
    `qtyminimum` int NOT NULL DEFAULT 0, `qtymaximum` int NOT NULL DEFAULT 0, `order` int NOT NULL DEFAULT 0, `hidden` int NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L120
CREATE TABLE tblproductconfigoptionssub (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `configid` int NOT NULL DEFAULT 0, `optionname` text NOT NULL,
    `sortorder` int NOT NULL DEFAULT 0, `hidden` int NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L121
CREATE TABLE tblhostingconfigoptions (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `relid` int NOT NULL DEFAULT 0, `configid` int NOT NULL DEFAULT 0,
    `optionid` int NOT NULL DEFAULT 0, `qty` int NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L122
CREATE TABLE tblorders (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `ordernum` bigint NOT NULL DEFAULT 0, `userid` int NOT NULL DEFAULT 0,
    `contactid` int NOT NULL DEFAULT 0, `requestor_id` int NOT NULL DEFAULT 0, `admin_requestor_id` int NOT NULL DEFAULT 0,
    `date` datetime NOT NULL DEFAULT '0000-00-00 00:00:00', `nameservers` text NOT NULL, `transfersecret` text NOT NULL, `renewals` text NOT NULL,
    `promocode` text NOT NULL, `promotype` text NOT NULL, `promovalue` text NOT NULL, `orderdata` text NOT NULL,
    `amount` decimal(16,2) NOT NULL DEFAULT '0.00', `paymentmethod` text NOT NULL, `invoiceid` int NOT NULL DEFAULT 0, `status` text NOT NULL,
    `ipaddress` text NOT NULL, `fraudmodule` text NOT NULL, `fraudoutput` text NOT NULL, `notes` text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L123
CREATE TABLE tblinvoices (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `userid` int NOT NULL DEFAULT 0, `invoicenum` text NOT NULL, `date` date NULL,
    `duedate` date NULL, `datepaid` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
    `last_capture_attempt` datetime NOT NULL DEFAULT '0000-00-00 00:00:00', `date_refunded` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
    `date_cancelled` datetime NOT NULL DEFAULT '0000-00-00 00:00:00', `subtotal` decimal(16,2) NOT NULL DEFAULT '0.00',
    `credit` decimal(16,2) NOT NULL DEFAULT '0.00', `tax` decimal(16,2) NOT NULL DEFAULT '0.00', `tax2` decimal(16,2) NOT NULL DEFAULT '0.00',
    `total` decimal(16,2) NOT NULL DEFAULT '0.00', `taxrate` decimal(10,3) NOT NULL DEFAULT '0.000',
    `taxrate2` decimal(10,3) NOT NULL DEFAULT '0.000', `status` text NOT NULL, `paymentmethod` text NOT NULL, `paymethodid` int NULL,
    `notes` text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L124
CREATE TABLE tblinvoiceitems (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `invoiceid` int NOT NULL DEFAULT 0, `userid` int NOT NULL DEFAULT 0,
    `type` varchar(30) NOT NULL DEFAULT '', `relid` int NOT NULL DEFAULT 0, `description` text NOT NULL,
    `amount` decimal(16,2) NOT NULL DEFAULT '0.00', `taxed` int NOT NULL DEFAULT 0, `duedate` date NULL, `paymentmethod` text NOT NULL,
    `notes` text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L125
CREATE TABLE tblupgrades (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `userid` int NOT NULL DEFAULT 0, `orderid` int NOT NULL DEFAULT 0,
    `type` enum('package','configoptions') NOT NULL, `date` date NOT NULL DEFAULT '0000-00-00', `relid` int NOT NULL DEFAULT 0,
    `originalvalue` text NOT NULL, `newvalue` text NOT NULL, `new_cycle` varchar(30) NOT NULL DEFAULT '',
    `amount` decimal(16,2) NOT NULL DEFAULT '0.00', `credit_amount` decimal(16,2) NOT NULL DEFAULT '0.00', `days_remaining` int NOT NULL DEFAULT 0,
    `total_days_in_cycle` int NOT NULL DEFAULT 0, `new_recurring_amount` decimal(16,2) NOT NULL DEFAULT '0.00',
    `recurringchange` decimal(16,2) NOT NULL DEFAULT '0.00', `status` enum('Pending','Completed') NOT NULL DEFAULT 'Pending',
    `paid` enum('Y','N') NOT NULL DEFAULT 'N'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L126
CREATE TABLE tblcancelrequests (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `date` datetime NOT NULL DEFAULT '0000-00-00 00:00:00', `relid` int NOT NULL DEFAULT 0,
    `reason` text NOT NULL, `type` text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L127
CREATE TABLE tblconfiguration (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `setting` varchar(64) NOT NULL UNIQUE, `value` text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L128
CREATE TABLE tblmodulelog (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `date` datetime NOT NULL DEFAULT '0000-00-00 00:00:00', `module` text NOT NULL,
    `action` text NOT NULL, `request` mediumtext NOT NULL, `response` mediumtext NOT NULL, `arrdata` mediumtext NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L129
CREATE TABLE tblactivitylog (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `date` datetime NOT NULL DEFAULT '0000-00-00 00:00:00', `description` text NOT NULL,
    `user` text NOT NULL, `userid` int NOT NULL DEFAULT 0, `user_id` int NOT NULL DEFAULT 0, `admin_id` int NOT NULL DEFAULT 0, `ipaddr` text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L130
CREATE TABLE tblemails (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `userid` int NOT NULL DEFAULT 0, `subject` text NOT NULL, `message` text NOT NULL,
    `date` datetime NULL, `to` text NULL, `cc` text NULL, `bcc` text NULL, `attachments` text NULL, `message_data` text NULL,
    `pending` int NOT NULL DEFAULT 0, `failed` int NOT NULL DEFAULT 0, `failure_reason` varchar(250) NOT NULL DEFAULT '',
    `retry_count` int NOT NULL DEFAULT 0, `campaign_id` int NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L132
CREATE TABLE tblmodulequeue (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `service_type` varchar(20) NOT NULL, `service_id` int unsigned NOT NULL,
    `module_name` varchar(64) NOT NULL, `module_action` varchar(64) NOT NULL, `last_attempt` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
    `last_attempt_error` text NOT NULL, `num_retries` smallint unsigned NOT NULL DEFAULT 0, `completed` tinyint NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L134
CREATE TABLE tblhostingaddons (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `orderid` int NOT NULL DEFAULT 0, `hostingid` int NOT NULL DEFAULT 0,
    `addonid` int NOT NULL DEFAULT 0, `userid` int NOT NULL DEFAULT 0, `server` int NOT NULL DEFAULT 0, `name` text NOT NULL,
    `qty` int unsigned NOT NULL DEFAULT 1, `firstpaymentamount` decimal(16,2) NOT NULL DEFAULT '0.00',
    `setupfee` decimal(16,2) NOT NULL DEFAULT '0.00', `recurring` decimal(16,2) NOT NULL DEFAULT '0.00', `billingcycle` text NOT NULL,
    `tax` text NOT NULL, `status` enum('Pending','Active','Suspended','Terminated','Cancelled','Fraud','Completed') NOT NULL DEFAULT 'Pending',
    `regdate` date NOT NULL DEFAULT '0000-00-00', `nextduedate` date NULL, `nextinvoicedate` date NOT NULL DEFAULT '0000-00-00',
    `termination_date` date NOT NULL DEFAULT '0000-00-00', `proratadate` date NOT NULL DEFAULT '0000-00-00', `paymentmethod` text NOT NULL,
    `notes` text NOT NULL, `subscriptionid` varchar(128) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- L135
CREATE TABLE tblbannedips (
    `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `ip` text NOT NULL, `reason` text NOT NULL,
    `expires` datetime NOT NULL DEFAULT '0000-00-00 00:00:00'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
