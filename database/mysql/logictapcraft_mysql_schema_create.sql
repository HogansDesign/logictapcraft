-- SPDX-License-Identifier: Apache-2.0
-- Copyright 2026 James F. Hogan, Jr.

-- LogicTapcraft schema (MySQL 8).
--
-- STARTER CODE: take it and alter it as you wish. It builds the tables the shipped repositories
-- (src/Repositories/) read and loads the operator catalog: logictapcraft_rule, logictapcraft_rule_history and
-- logictapcraft_operator for RuleRepository, logictapcraft_practice_data for the Practice Lane's PracticeDataRepository (used in the
-- practice store's database; in any other it stays empty), and logictapcraft_rule_runs and logictapcraft_rule_hits for
-- Hits\RuleHitRepository (written only when the config's hits key turns them on). It holds no rules: rules
-- are JSON, loaded into your store by your own means. LogicTapcraft itself needs no database: rules can
-- come from any store behind RuleRepositoryInterface.
--
-- FOR A NEW, EMPTY DATABASE ONLY. It DROPS the logictapcraft_rule, logictapcraft_operator, logictapcraft_practice_data,
-- logictapcraft_rule_history, logictapcraft_rule_runs and logictapcraft_rule_hits tables if they exist, with every rule, its
-- history, every data source and every recorded run in them, then re-creates them. Never run it against a database whose rules you keep.
--
-- Plain SQL, maintained by hand; there are no migrations.

-- Strict SQL for this session, so a row that doesn't fit the table fails instead of being truncated.
SET @old_sql_mode = @@SESSION.sql_mode;
-- NO_BACKSLASH_ESCAPES: a backslash in this file is a backslash, so the one escaping rule for text here
-- is SQL's own: an apostrophe is doubled ('O''Hogan').
SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,NO_BACKSLASH_ESCAPES';
-- The text in this file is UTF-8 (accents, emoji), sent as utf8mb4.
SET NAMES utf8mb4 COLLATE utf8mb4_0900_bin;
SET @old_foreign_key_checks = @@FOREIGN_KEY_CHECKS;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `logictapcraft_rule_hits`;
DROP TABLE IF EXISTS `logictapcraft_rule_runs`;
DROP TABLE IF EXISTS `logictapcraft_rule_history`;
DROP TABLE IF EXISTS `logictapcraft_rule`;
DROP TABLE IF EXISTS `logictapcraft_operator`;
DROP TABLE IF EXISTS `logictapcraft_practice_data`;

CREATE TABLE IF NOT EXISTS `logictapcraft_operator` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL,
  `type` enum('NUMERIC','STRING','BOOLEAN','DATE') NOT NULL,
  `description` text,
  `arguments` json NOT NULL COMMENT 'What a rule using the operator may say: its data paths, its criteria''s form, the profiles its values are held to. The triggers on logictapcraft_rule read it; database/operators.json holds the same',
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`),
  CONSTRAINT `logictapcraft_operator_arguments` CHECK (JSON_TYPE(`arguments`) = 'OBJECT')
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin COMMENT='Stores valid operators for rules';

-- The Practice Lane's data sources: the data a student's rules are run on, as the engine reads it (one
-- record per source, {"order": {"total": 420}}). Each is one student's (student_email, the user acting),
-- who has at most one. A data source owns the practice rules that point at it
-- (logictapcraft_rule.practice_data_id): deleting it deletes them; deleting a rule keeps it. created_at is kept so
-- old ones can be cleared out.
CREATE TABLE IF NOT EXISTS `logictapcraft_practice_data` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `student_email` varchar(255) NOT NULL COMMENT 'The student whose data source it is: the user acting, any text but blank, never checked for a form',
  `data` json NOT NULL COMMENT 'The data as the engine reads it: an object of records, one per source',
  `updated_by` varchar(255) NOT NULL,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `student_email` (`student_email`),
  CONSTRAINT `logictapcraft_practice_data_student` CHECK (TRIM(`student_email`) <> ''),
  CONSTRAINT `logictapcraft_practice_data_object` CHECK (JSON_TYPE(`data`) = 'OBJECT')
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin COMMENT='The Practice Lane''s data sources, one per student, each the owner of its practice rules';

CREATE TABLE IF NOT EXISTS `logictapcraft_rule` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `active` tinyint NOT NULL DEFAULT '0' COMMENT 'ADD/REMOVE a rule from consideration: a rule starts off (left out of an insert, it is stored off); a row handed to the engine without it is refused by both Rule classes',
  `type` varchar(64) NOT NULL COMMENT 'A grouping the host targets, with area (free text, e.g. STATUS, FORM_LOAD)',
  `area` varchar(128) NOT NULL COMMENT 'A grouping within type, with it naming one tap''s rules (free text, e.g. TIME_OFF_REQUEST, MANAGER_REVIEW)',
  `sequence` smallint unsigned NOT NULL COMMENT 'Evaluation order within the Tap Rules (type, area): a whole number, 1 to n with no gap, unique in the set; required, no default. A set holds at most 999 rules (Rule::MOST_RULES); the room above is the stores'' own, to move a rule. A sub-rule''s sequence (5.1 under rule 5) is in sub_rule',
  `target` varchar(1000) NOT NULL COMMENT 'JSON array of strings; evaluated field(s)',
  `operator_id` int unsigned NOT NULL COMMENT 'References logictapcraft_operator.id',
  `criteria` text DEFAULT NULL COMMENT 'Defines RIGHT SIDE of equation in base rule evaluation: JSON as text, at most 65,535 bytes (the Rule Editor refuses more)',
  `sub_rule` json DEFAULT NULL COMMENT 'JSON array of conditional sub-rules',
  `on_fail` enum('RESTRICT','WARN','LOG') DEFAULT NULL COMMENT 'Determines action on failure (required, no default: see logictapcraft_on_fail_required)',
  `on_pass` enum('CONTINUE','WARN') DEFAULT NULL COMMENT 'Determines action on pass (required, no default: see logictapcraft_on_pass_required)',
  `reaction` json DEFAULT NULL COMMENT 'JSON array of reaction objects',
  `pass` varchar(255) DEFAULT NULL COMMENT 'Success message',
  `fail` varchar(255) DEFAULT NULL COMMENT 'Failure message',
  `warn` varchar(255) DEFAULT NULL COMMENT 'Warning message',
  `description` varchar(2000) DEFAULT NULL COMMENT 'Why the rule exists, in the author''s own words: free text, at most 2000 characters (an accent or an emoji is one); its first line leads the rule in Rule Manager',
  `tags` json NOT NULL DEFAULT (JSON_ARRAY()) COMMENT 'The author''s labels for finding the rule: a JSON array of text, [] for none (left out of an insert, it is []); each tag is held by both Rule classes, never read by evaluation',
  `updated_by` varchar(255) NOT NULL,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `practice_data_id` bigint unsigned DEFAULT NULL COMMENT 'The Practice Lane: the data source that owns this rule (deleted with it); NULL for every other rule. Not part of the rule: RuleRepository never reads or writes it',
  PRIMARY KEY (`id`),
  UNIQUE KEY `type_area_sequence` (`type`, `area`, `sequence`),
  KEY `operator_id` (`operator_id`),
  KEY `practice_data_id` (`practice_data_id`),
  CONSTRAINT `logictapcraft_sequence_positive` CHECK (`sequence` >= 1),
  CONSTRAINT `logictapcraft_tags_list` CHECK (JSON_TYPE(`tags`) = 'ARRAY'),
  -- A list, or one bare object (read as a list of one), or nothing: never a number, text or true.
  CONSTRAINT `logictapcraft_sub_rule_list` CHECK (`sub_rule` IS NULL OR JSON_TYPE(`sub_rule`) IN ('ARRAY', 'OBJECT', 'NULL')),
  CONSTRAINT `logictapcraft_reaction_list` CHECK (`reaction` IS NULL OR JSON_TYPE(`reaction`) IN ('ARRAY', 'OBJECT', 'NULL')),
  -- Required with no default. NOT NULL would not do it: MySQL gives a NOT NULL enum its first value
  -- when an INSERT leaves it out. Left out, these are NULL, and the CHECK refuses the row.
  CONSTRAINT `logictapcraft_on_fail_required` CHECK (`on_fail` IS NOT NULL),
  CONSTRAINT `logictapcraft_on_pass_required` CHECK (`on_pass` IS NOT NULL),
  CONSTRAINT `logictapcraft_ibfk_1` FOREIGN KEY (`operator_id`) REFERENCES `logictapcraft_operator` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `logictapcraft_practice_data_owns` FOREIGN KEY (`practice_data_id`) REFERENCES `logictapcraft_practice_data` (`id`) ON DELETE CASCADE
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  -- Binary collation, no padding: (type, area) is matched exactly, as both engines compare, so "test",
  -- "TEST " and "TÉST" are never "TEST" (the server default, utf8mb4_0900_ai_ci, would say they are).
  COMMENT='Holds rules used to restrict actions on source data';

-- Every rule's history, kept by the triggers below (never written by hand): one row per rule per save, the
-- rule as that save left it. Its first row is its origin (kind origin, written when the rule is inserted),
-- kept as long as the rule; after it, the last 50 revisions (kind revision); the newest row is the rule as
-- it stands. Deleting a rule deletes its history. The columns are logictapcraft_rule's, as they were.
CREATE TABLE IF NOT EXISTS `logictapcraft_rule_history` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `rule_id` bigint unsigned NOT NULL COMMENT 'The rule this is a version of',
  `kind` enum('origin','revision') NOT NULL COMMENT 'origin: the rule as first saved, never trimmed; revision: as a later save left it',
  `change_id` varchar(64) DEFAULT NULL COMMENT 'The save that wrote it (@logictapcraft_change, set once per save by RuleRepository): every step of one save folds into one row. NULL for a change made with no save around it (SQL typed by hand), one row per statement',
  `active` tinyint NOT NULL,
  `type` varchar(64) NOT NULL,
  `area` varchar(128) NOT NULL,
  `sequence` smallint unsigned NOT NULL,
  `target` varchar(1000) NOT NULL,
  `operator_id` int unsigned NOT NULL,
  `criteria` text DEFAULT NULL,
  `sub_rule` json DEFAULT NULL,
  `on_fail` enum('RESTRICT','WARN','LOG') NOT NULL,
  `on_pass` enum('CONTINUE','WARN') NOT NULL,
  `reaction` json DEFAULT NULL,
  `pass` varchar(255) DEFAULT NULL,
  `fail` varchar(255) DEFAULT NULL,
  `warn` varchar(255) DEFAULT NULL,
  `description` varchar(2000) DEFAULT NULL,
  `tags` json NOT NULL,
  `updated_by` varchar(255) NOT NULL,
  `updated_at` datetime NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `rule_change` (`rule_id`, `change_id`),
  KEY `change_rule` (`change_id`, `rule_id`),
  CONSTRAINT `logictapcraft_history_of` FOREIGN KEY (`rule_id`) REFERENCES `logictapcraft_rule` (`id`) ON DELETE CASCADE
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin COMMENT='Each rule''s versions: its origin and its last 50 revisions, kept by triggers';

-- Rule hits: what each rule did at runtime, written by Hits\RuleHitRepository when the config's hits key turns them
-- on (left out, both stay empty). One run per evaluation, the result exactly as the caller got it; one hit per
-- parent rule in it, its fields computed from that result when the run is written. Every record purges the runs
-- older than the days it is given (the config's hits.keepDays), a batch at a time; a run's hits go with it, and a
-- rule's hits go with the rule. A run outlives a deleted rule until it ages out: its result is the whole set's.
CREATE TABLE IF NOT EXISTS `logictapcraft_rule_runs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `type` varchar(64) NOT NULL COMMENT 'The tap''s type',
  `area` varchar(128) NOT NULL COMMENT 'The tap''s area',
  `port` enum('php','js') NOT NULL COMMENT 'The engine that decided',
  `success` tinyint NOT NULL COMMENT 'The result''s verdict: 1 passed, 0 blocked',
  `conclusion_by` decimal(6,3) DEFAULT NULL COMMENT 'The sequence that decided it (5, or a sub-rule''s 5.3); NULL when the set passed, or could not be evaluated at all',
  `elapsed_us` int unsigned NOT NULL COMMENT 'The whole evaluation in microseconds, its data sources'' loading included where the caller timed it',
  `ran_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `ran_at` (`ran_at`),
  KEY `set_ran_at` (`type`, `area`, `ran_at`)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin COMMENT='One row per evaluation recorded: its verdict and time, never its result; purged by age';

CREATE TABLE IF NOT EXISTS `logictapcraft_rule_hits` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `run_id` bigint unsigned NOT NULL COMMENT 'The run (evaluation) this hit is part of',
  `rule_id` bigint unsigned NOT NULL COMMENT 'The parent rule',
  `type` varchar(64) NOT NULL,
  `area` varchar(128) NOT NULL,
  `sequence` smallint unsigned NOT NULL COMMENT 'The parent''s place in its set at the time',
  `outcome` enum('PASS','FAIL','DROPPED') NOT NULL COMMENT 'The parent''s own: DROPPED is out of the set, named in the result''s engine_error',
  `blocked` tinyint NOT NULL COMMENT '1 when this rule, or one of its sub-rules, decided the set (conclusion_by)',
  `sub_rule` decimal(6,3) DEFAULT NULL COMMENT 'The first of its sub-rules, in sequence order, that did not pass (5.3); NULL when every one passed or none ran',
  `sub_outcome` enum('FAIL','DROPPED') DEFAULT NULL COMMENT 'What that sub-rule did; NULL with sub_rule',
  `elapsed_us` int unsigned NOT NULL COMMENT 'The parent and its sub-rules in microseconds',
  `hit_at` datetime(3) NOT NULL COMMENT 'Its run''s ran_at',
  PRIMARY KEY (`id`),
  KEY `hit_at` (`hit_at`),
  KEY `rule_hit_at` (`rule_id`, `hit_at`),
  KEY `set_hit_at` (`type`, `area`, `hit_at`),
  KEY `run_id` (`run_id`),
  CONSTRAINT `logictapcraft_sub_outcome_with_sub_rule` CHECK ((`sub_rule` IS NULL) = (`sub_outcome` IS NULL)),
  CONSTRAINT `logictapcraft_hit_of_run` FOREIGN KEY (`run_id`) REFERENCES `logictapcraft_rule_runs` (`id`) ON DELETE CASCADE,
  CONSTRAINT `logictapcraft_hit_of_rule` FOREIGN KEY (`rule_id`) REFERENCES `logictapcraft_rule` (`id`) ON DELETE CASCADE
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin COMMENT='One row per parent rule per run: what it did, computed from its run''s result';

SET FOREIGN_KEY_CHECKS = @old_foreign_key_checks;

-- The operator catalog. Rules reference operators by name in rule_definition.json, never by id.
INSERT INTO `logictapcraft_operator` (`id`, `name`, `type`, `description`, `arguments`) VALUES
  (1, 'exists', 'BOOLEAN', 'Checks if a field has a value',
   '{"paths":{"target":{"count":[1],"expected":"exists reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"exists reads one data path: [\"source.field\"]"}},"criteria":{"form":"none","expected":"exists takes no criteria"},"values":{"field":"exists","reference":null}}'),
  (2, 'is_true', 'BOOLEAN', 'Checks if a field holds true: true, "true", 1 or "1"',
   '{"paths":{"target":{"count":[1],"expected":"is_true reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"is_true reads one data path: [\"source.field\"]"}},"criteria":{"form":"none","expected":"is_true takes no criteria"},"values":{"field":"boolean","reference":null}}'),
  (3, 'is_false', 'BOOLEAN', 'Checks if a field holds false: false, "false", 0 or "0"',
   '{"paths":{"target":{"count":[1],"expected":"is_false reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"is_false reads one data path: [\"source.field\"]"}},"criteria":{"form":"none","expected":"is_false takes no criteria"},"values":{"field":"boolean","reference":null}}'),
  (4, 'regex', 'STRING', 'Matches a field against a regex pattern',
   '{"paths":{"target":{"count":[1],"expected":"regex reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"regex reads one data path: [\"source.field\"]"}},"criteria":{"form":"list","length":[1,1],"entries":["pattern"],"expected":"one pattern or data reference: [\"^[A-Z]{3}$\"] or [\"{{ policy.code_pattern }}\"]","explain":false,"outside_pattern":"outside the regex syntax both ports share"},"values":{"field":"text","reference":"pattern_reference"}}'),
  (5, 'num_>', 'NUMERIC', 'Numeric greater than comparison',
   '{"paths":{"target":{"count":[1],"expected":"num_> reads one data path: [\"source.field\"]"},"depends":{"count":[1,2],"expected":"a numeric sub-rule takes one depends (with criteria) or two (compared, no criteria)"}},"criteria":{"form":"list","length":[1,1],"entries":["number","reference"],"expected":"one number or data reference: [180] or [\"{{ policy.max_days }}\"]","two_depends":{"form":"none","expected":"two depends are compared with each other, with no criteria"}},"values":{"field":"number","reference":"bound"}}'),
  (6, 'num_>=', 'NUMERIC', 'Numeric greater than or equal comparison',
   '{"paths":{"target":{"count":[1],"expected":"num_>= reads one data path: [\"source.field\"]"},"depends":{"count":[1,2],"expected":"a numeric sub-rule takes one depends (with criteria) or two (compared, no criteria)"}},"criteria":{"form":"list","length":[1,1],"entries":["number","reference"],"expected":"one number or data reference: [180] or [\"{{ policy.max_days }}\"]","two_depends":{"form":"none","expected":"two depends are compared with each other, with no criteria"}},"values":{"field":"number","reference":"bound"}}'),
  (7, 'num_<', 'NUMERIC', 'Numeric less than comparison',
   '{"paths":{"target":{"count":[1],"expected":"num_< reads one data path: [\"source.field\"]"},"depends":{"count":[1,2],"expected":"a numeric sub-rule takes one depends (with criteria) or two (compared, no criteria)"}},"criteria":{"form":"list","length":[1,1],"entries":["number","reference"],"expected":"one number or data reference: [180] or [\"{{ policy.max_days }}\"]","two_depends":{"form":"none","expected":"two depends are compared with each other, with no criteria"}},"values":{"field":"number","reference":"bound"}}'),
  (8, 'num_<=', 'NUMERIC', 'Numeric less than or equal comparison',
   '{"paths":{"target":{"count":[1],"expected":"num_<= reads one data path: [\"source.field\"]"},"depends":{"count":[1,2],"expected":"a numeric sub-rule takes one depends (with criteria) or two (compared, no criteria)"}},"criteria":{"form":"list","length":[1,1],"entries":["number","reference"],"expected":"one number or data reference: [180] or [\"{{ policy.max_days }}\"]","two_depends":{"form":"none","expected":"two depends are compared with each other, with no criteria"}},"values":{"field":"number","reference":"bound"}}'),
  (9, 'num_=', 'NUMERIC', 'Numeric equality comparison',
   '{"paths":{"target":{"count":[1],"expected":"num_= reads one data path: [\"source.field\"]"},"depends":{"count":[1,2],"expected":"a numeric sub-rule takes one depends (with criteria) or two (compared, no criteria)"}},"criteria":{"form":"list","length":[1,1],"entries":["number","reference"],"expected":"one number or data reference: [180] or [\"{{ policy.max_days }}\"]","two_depends":{"form":"none","expected":"two depends are compared with each other, with no criteria"}},"values":{"field":"number","reference":"bound"}}'),
  (10, 'num_!=', 'NUMERIC', 'Numeric inequality comparison',
   '{"paths":{"target":{"count":[1],"expected":"num_!= reads one data path: [\"source.field\"]"},"depends":{"count":[1,2],"expected":"a numeric sub-rule takes one depends (with criteria) or two (compared, no criteria)"}},"criteria":{"form":"list","length":[1,1],"entries":["number","reference"],"expected":"one number or data reference: [180] or [\"{{ policy.max_days }}\"]","two_depends":{"form":"none","expected":"two depends are compared with each other, with no criteria"}},"values":{"field":"number","reference":"bound"}}'),
  (11, 'str_=', 'STRING', 'String equality comparison',
   '{"paths":{"target":{"count":[1],"expected":"str_= reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"str_= reads one data path: [\"source.field\"]"}},"criteria":{"form":"list","length":[1,1],"entries":["text","reference"],"expected":"one text or data reference: [\"SICK\"] or [\"{{ policy.code }}\"]"},"values":{"field":"text","reference":"text_reference"}}'),
  (12, 'str_!=', 'STRING', 'String inequality comparison',
   '{"paths":{"target":{"count":[1],"expected":"str_!= reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"str_!= reads one data path: [\"source.field\"]"}},"criteria":{"form":"list","length":[1,1],"entries":["text","reference"],"expected":"one text or data reference: [\"SICK\"] or [\"{{ policy.code }}\"]"},"values":{"field":"text","reference":"text_reference"}}'),
  (13, 'in_set', 'STRING', 'Checks if a value is within a given set',
   '{"paths":{"target":{"count":[1],"expected":"in_set reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"in_set reads one data path: [\"source.field\"]"}},"criteria":{"form":"set","entries":["text","number","boolean","nothing","reference"],"expected":"a list of text, numbers, booleans, null and data references","each":"each entry is text, a number, a boolean, null or a data reference","text_safe_numbers":"a number in a set is 0, or 0.000001 to 9007199254740991 either side of 0; write a larger or smaller one as text, \"9007199254740993\""},"values":{"field":"set_value","reference":"set_reference"}}'),
  (14, 'between', 'NUMERIC', 'Checks if a value falls within a range',
   '{"paths":{"target":{"count":[1],"expected":"between reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"between reads one data path: [\"source.field\"]"}},"criteria":{"form":"list","length":[2,2],"entries":["number","reference"],"expected":"[lower, upper], each a number or data reference","ascending":"the lower limit comes first: [lower, upper]"},"values":{"field":"number","reference":"range_bound"}}'),
  (15, 'date_tolerance', 'DATE', 'Returns true when the time between two dates, in days, is at least the minimum (and at most the maximum). Expects 2 dates; criteria: [min] or [min, max]. A date is YYYY-MM-DD or YYYY-MM-DD HH:MM:SS, with no zone.',
   '{"paths":{"target":{"count":[2],"expected":"date_tolerance reads two dates: [\"source.from\", \"source.to\"]"},"depends":{"count":[2],"expected":"date_tolerance reads two dates: [\"source.from\", \"source.to\"]"}},"criteria":{"form":"list","length":[1,2],"entries":["number","reference"],"expected":"[min] or [lower, upper] days, each a number or data reference","ascending":"the lower limit comes first: [lower, upper] days"},"values":{"field":"date","reference":"range_bound"}}'),
  (16, 'not_in_set', 'STRING', 'Checks if a value NOT IN a given set',
   '{"paths":{"target":{"count":[1],"expected":"not_in_set reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"not_in_set reads one data path: [\"source.field\"]"}},"criteria":{"form":"set","entries":["text","number","boolean","nothing","reference"],"expected":"a list of text, numbers, booleans, null and data references","each":"each entry is text, a number, a boolean, null or a data reference","text_safe_numbers":"a number in a set is 0, or 0.000001 to 9007199254740991 either side of 0; write a larger or smaller one as text, \"9007199254740993\""},"values":{"field":"set_value","reference":"set_reference"}}'),
  (17, 'days_from_today_>=', 'DATE', 'Returns true when the calendar days from today to the date are at least the criteria. "Today" is the UTC calendar date. Expects 1 date; criteria: [N]. A date is YYYY-MM-DD or YYYY-MM-DD HH:MM:SS, with no zone.',
   '{"paths":{"target":{"count":[1],"expected":"days_from_today_>= reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"days_from_today_>= reads one data path: [\"source.field\"]"}},"criteria":{"form":"list","length":[1,1],"entries":["number","reference"],"expected":"one number of days or data reference: [10] or [\"{{ policy.notice_days }}\"]"},"values":{"field":"date","reference":"bound"}}'),
  (18, 'day_of_month_<=', 'DATE', 'Returns true when the day of the month of the date is at most the criteria. Expects 1 date; criteria: [N]. A date is YYYY-MM-DD or YYYY-MM-DD HH:MM:SS, with no zone.',
   '{"paths":{"target":{"count":[1],"expected":"day_of_month_<= reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"day_of_month_<= reads one data path: [\"source.field\"]"}},"criteria":{"form":"list","length":[1,1],"entries":["number","reference"],"expected":"one number of days or data reference: [10] or [\"{{ policy.notice_days }}\"]"},"values":{"field":"date","reference":"bound"}}'),
  (19, 'days_from_today_<=', 'DATE', 'Returns true when the calendar days from today to the date are at most the criteria. "Today" is the UTC calendar date. Expects 1 date; criteria: [N]. A date is YYYY-MM-DD or YYYY-MM-DD HH:MM:SS, with no zone.',
   '{"paths":{"target":{"count":[1],"expected":"days_from_today_<= reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"days_from_today_<= reads one data path: [\"source.field\"]"}},"criteria":{"form":"list","length":[1,1],"entries":["number","reference"],"expected":"one number of days or data reference: [10] or [\"{{ policy.notice_days }}\"]"},"values":{"field":"date","reference":"bound"}}'),
  (20, 'is_empty', 'BOOLEAN', 'Checks that a field in the data holds nothing',
   '{"paths":{"target":{"count":[1],"expected":"is_empty reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"is_empty reads one data path: [\"source.field\"]"}},"criteria":{"form":"none","expected":"is_empty takes no criteria"},"values":{"field":"is_empty","reference":null}}'),
  (21, 'outside', 'NUMERIC', 'Checks if a value falls outside a range: below the lower limit or above the upper',
   '{"paths":{"target":{"count":[1],"expected":"outside reads one data path: [\"source.field\"]"},"depends":{"count":[1],"expected":"outside reads one data path: [\"source.field\"]"}},"criteria":{"form":"list","length":[2,2],"entries":["number","reference"],"expected":"[lower, upper], each a number or data reference","ascending":"the lower limit comes first: [lower, upper]"},"values":{"field":"number","reference":"range_bound"}}');

-- The rule grammar, read from the catalog: a rule's target, criteria and sub-rules are held, as they are
-- written, to its operator's arguments (logictapcraft_operator.arguments), the grammar both Rule classes
-- enforce. A row that breaks it is refused with SQLSTATE 45000 and "<field>: <what is wrong>", at most 128
-- characters (MySQL's limit for a SIGNAL message). Only what the catalog states is checked here: a
-- reaction's shape, a sub-rule's sequence and its messages stay with the Rule classes, and a regex
-- pattern is held only to being one non-empty pattern or a reference (its shared syntax is checked by
-- both Rule classes, and again when a referenced pattern is read). The functions read no rule and write
-- nothing. Created under this file's sql_mode, so a backslash below is a backslash.

DROP FUNCTION IF EXISTS `logictapcraft_text`;
DROP FUNCTION IF EXISTS `logictapcraft_type`;
DROP FUNCTION IF EXISTS `logictapcraft_json`;
DROP FUNCTION IF EXISTS `logictapcraft_reference_path`;
DROP FUNCTION IF EXISTS `logictapcraft_is_path`;
DROP FUNCTION IF EXISTS `logictapcraft_is_reference`;
DROP FUNCTION IF EXISTS `logictapcraft_is_text`;
DROP FUNCTION IF EXISTS `logictapcraft_is_number`;
DROP FUNCTION IF EXISTS `logictapcraft_is_text_safe_number`;
DROP FUNCTION IF EXISTS `logictapcraft_is_number_text`;
DROP FUNCTION IF EXISTS `logictapcraft_is_kind`;
DROP FUNCTION IF EXISTS `logictapcraft_entry_problem`;
DROP FUNCTION IF EXISTS `logictapcraft_shape_problem`;
DROP FUNCTION IF EXISTS `logictapcraft_criteria_problem`;
DROP FUNCTION IF EXISTS `logictapcraft_is_path_list`;
DROP FUNCTION IF EXISTS `logictapcraft_paths_problem`;
DROP FUNCTION IF EXISTS `logictapcraft_rule_problem`;
DROP PROCEDURE IF EXISTS `logictapcraft_history_keep`;
DROP PROCEDURE IF EXISTS `logictapcraft_history_trim`;
DROP PROCEDURE IF EXISTS `logictapcraft_history_settle`;

DELIMITER $$

-- "{{ source.field }}", the whole entry, ASCII whitespace inside the braces optional: the path it names, else NULL.
-- A JSON value as text, in this schema's collation (JSON_UNQUOTE gives utf8mb4_bin, which pads: "  " would equal "").
CREATE FUNCTION `logictapcraft_text`(e JSON) RETURNS TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin DETERMINISTIC NO SQL
  RETURN JSON_UNQUOTE(e)$$

-- JSON_TYPE() and a JSON value written as JSON, in this schema's collation, as logictapcraft_text().
CREATE FUNCTION `logictapcraft_type`(e JSON) RETURNS VARCHAR(20) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin DETERMINISTIC NO SQL
  RETURN JSON_TYPE(e)$$

CREATE FUNCTION `logictapcraft_json`(e JSON) RETURNS TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin DETERMINISTIC NO SQL
  RETURN CAST(e AS CHAR)$$

CREATE FUNCTION `logictapcraft_reference_path`(e JSON) RETURNS TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin DETERMINISTIC NO SQL
BEGIN
  DECLARE s TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin;
  IF e IS NULL OR logictapcraft_type(e) <> 'STRING' THEN RETURN NULL; END IF;
  SET s = logictapcraft_text(e);
  IF NOT REGEXP_LIKE(s, '^\{\{[ \t\n\x{000B}\f\r]*[^{}]*?[ \t\n\x{000B}\f\r]*\}\}\z', 'c') THEN RETURN NULL; END IF;
  RETURN REGEXP_REPLACE(s, '^\{\{[ \t\n\x{000B}\f\r]*([^{}]*?)[ \t\n\x{000B}\f\r]*\}\}\z', '$1', 1, 0, 'c');
END$$

-- A data path: source.field[.more], letters, digits, _ and - (Rule::REFERENCE).
CREATE FUNCTION `logictapcraft_is_path`(s TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin) RETURNS BOOLEAN DETERMINISTIC NO SQL
  RETURN s IS NOT NULL AND REGEXP_LIKE(s, '^[A-Za-z_][A-Za-z0-9_-]*(\.[A-Za-z0-9_-]+)+\z', 'c')$$

CREATE FUNCTION `logictapcraft_is_reference`(e JSON) RETURNS BOOLEAN DETERMINISTIC NO SQL
  RETURN COALESCE(logictapcraft_is_path(logictapcraft_reference_path(e)), FALSE)$$

-- Text the author typed: not blank, no {{ or }}, no space at either end (Rule::EDGE_SPACE).
CREATE FUNCTION `logictapcraft_is_text`(e JSON) RETURNS BOOLEAN DETERMINISTIC NO SQL
BEGIN
  DECLARE s TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin;
  IF e IS NULL OR logictapcraft_type(e) <> 'STRING' THEN RETURN FALSE; END IF;
  SET s = logictapcraft_text(e);
  RETURN REGEXP_LIKE(s, '[^ \t\n\r\x{0000}\x{000B}]', 'c')
    AND LOCATE('{{', s) = 0 AND LOCATE('}}', s) = 0
    AND NOT REGEXP_LIKE(s, '^[\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200B}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]|[\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200B}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]\z', 'c');
END$$

CREATE FUNCTION `logictapcraft_is_number`(e JSON) RETURNS BOOLEAN DETERMINISTIC NO SQL
  RETURN e IS NOT NULL AND logictapcraft_type(e) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL')$$

-- 0, or 0.000001 to 9007199254740991 either side of 0: a number both ports write as the same text.
CREATE FUNCTION `logictapcraft_is_text_safe_number`(e JSON) RETURNS BOOLEAN DETERMINISTIC NO SQL
BEGIN
  DECLARE v DOUBLE;
  SET v = ABS(CAST(logictapcraft_text(e) AS DOUBLE));
  RETURN v = 0 OR (v >= 0.000001 AND v <= 9007199254740991);
END$$

-- Text that is a number: trimmed of space, tab, CR, LF, NUL and VT, a sign, digits with a fraction and an exponent, finite.
CREATE FUNCTION `logictapcraft_is_number_text`(e JSON) RETURNS BOOLEAN DETERMINISTIC NO SQL
BEGIN
  DECLARE t TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin;
  DECLARE minus VARCHAR(1) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT '';
  IF e IS NULL OR logictapcraft_type(e) <> 'STRING' THEN RETURN FALSE; END IF;
  SET t = REGEXP_REPLACE(logictapcraft_text(e), '^[ \t\n\r\x{0000}\x{000B}]+|[ \t\n\r\x{0000}\x{000B}]+\z', '', 1, 0, 'c');
  IF NOT REGEXP_LIKE(t, '^[+-]?([0-9]+\.?[0-9]*|\.[0-9]+)([eE][+-]?[0-9]+)?\z', 'c') THEN RETURN FALSE; END IF;
  -- Finite: written as JSON writes a number, it parses (JSON refuses 1e999, as both ports do).
  IF LEFT(t, 1) IN ('+', '-') THEN SET minus = IF(LEFT(t, 1) = '-', '-', ''); SET t = SUBSTRING(t, 2); END IF;
  SET t = REGEXP_REPLACE(t, '^0+([0-9])', '$1', 1, 0, 'c');
  IF LEFT(t, 1) = '.' THEN SET t = CONCAT('0', t); END IF;
  SET t = REGEXP_REPLACE(t, '\.([eE]|\z)', '$1', 1, 0, 'c');
  RETURN JSON_VALID(CONCAT(minus, t));
END$$

-- Whether an entry is one of the catalog's entry kinds.
CREATE FUNCTION `logictapcraft_is_kind`(e JSON, kinds JSON) RETURNS BOOLEAN DETERMINISTIC NO SQL
BEGIN
  DECLARE i INT DEFAULT 0;
  DECLARE kind TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin;
  WHILE i < JSON_LENGTH(kinds) DO
    SET kind = logictapcraft_text(JSON_EXTRACT(kinds, CONCAT('$[', i, ']')));
    IF (kind = 'number' AND logictapcraft_is_number(e))
      OR (kind = 'reference' AND logictapcraft_is_reference(e))
      OR (kind = 'text' AND logictapcraft_is_text(e))
      OR (kind = 'boolean' AND logictapcraft_type(e) = 'BOOLEAN')
      OR (kind = 'nothing' AND (logictapcraft_type(e) = 'NULL' OR (logictapcraft_type(e) = 'STRING' AND logictapcraft_text(e) = '')))
      OR (kind = 'pattern' AND logictapcraft_type(e) = 'STRING' AND logictapcraft_text(e) <> '') THEN
      RETURN TRUE;
    END IF;
    SET i = i + 1;
  END WHILE;
  RETURN FALSE;
END$$

-- The entry-level refusals every operator shares, or NULL.
CREATE FUNCTION `logictapcraft_entry_problem`(e JSON) RETURNS TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin DETERMINISTIC NO SQL
BEGIN
  DECLARE s TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin;
  IF logictapcraft_type(e) <> 'STRING' THEN RETURN NULL; END IF;
  SET s = logictapcraft_text(e);
  IF s = '' THEN RETURN 'the empty text "": an empty value drops its rule, so it is never compared'; END IF;
  IF logictapcraft_reference_path(e) IS NOT NULL AND NOT logictapcraft_is_reference(e) THEN
    RETURN CONCAT('a data reference names a path, {{ source.field }}: ', logictapcraft_json(e));
  END IF;
  IF (LOCATE('{{', s) > 0 OR LOCATE('}}', s) > 0) AND NOT logictapcraft_is_reference(e) THEN
    RETURN CONCAT('a data reference is written alone in its entry, "{{ source.field }}": ', logictapcraft_json(e));
  END IF;
  IF NOT logictapcraft_is_reference(e) AND NOT logictapcraft_is_text(e) THEN
    RETURN CONCAT('text has no surrounding space: ', logictapcraft_json(e));
  END IF;
  RETURN NULL;
END$$

-- The most specific reason a list's entries fail, else the operator's expected form.
CREATE FUNCTION `logictapcraft_shape_problem`(c JSON, expected TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin) RETURNS TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin DETERMINISTIC NO SQL
BEGIN
  DECLARE i INT DEFAULT 0;
  DECLARE e JSON;
  DECLARE problem TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin;
  IF c IS NULL OR logictapcraft_type(c) <> 'ARRAY' THEN RETURN expected; END IF;
  WHILE i < JSON_LENGTH(c) DO
    SET problem = logictapcraft_entry_problem(JSON_EXTRACT(c, CONCAT('$[', i, ']')));
    IF problem IS NOT NULL THEN RETURN problem; END IF;
    SET i = i + 1;
  END WHILE;
  SET i = 0;
  WHILE i < JSON_LENGTH(c) DO
    SET e = JSON_EXTRACT(c, CONCAT('$[', i, ']'));
    IF logictapcraft_type(e) = 'STRING' AND logictapcraft_is_path(logictapcraft_text(e)) THEN
      RETURN CONCAT('a data reference is written "{{ ', logictapcraft_text(e), ' }}", not ', logictapcraft_json(e));
    END IF;
    IF logictapcraft_is_number_text(e) THEN
      RETURN CONCAT('a number is written as a number: [', logictapcraft_text(e), '], not ["', logictapcraft_text(e), '"]');
    END IF;
    SET i = i + 1;
  END WHILE;
  RETURN expected;
END$$

-- What is wrong with an operator's criteria, read from its arguments in the catalog, or NULL.
-- depends: a sub-rule's depends count; NULL for a parent.
CREATE FUNCTION `logictapcraft_criteria_problem`(op_name VARCHAR(50) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin, c JSON, depends INT) RETURNS TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin READS SQL DATA
BEGIN
  DECLARE form JSON;
  DECLARE kinds JSON;
  DECLARE e JSON;
  DECLARE i INT DEFAULT 0;
  DECLARE n INT;
  DECLARE ok BOOLEAN DEFAULT TRUE;
  DECLARE problem TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin;
  SELECT JSON_EXTRACT(arguments, '$.criteria') INTO form FROM logictapcraft_operator WHERE name = op_name;
  IF form IS NULL THEN RETURN NULL; END IF;
  IF depends = 2 AND JSON_CONTAINS_PATH(form, 'one', '$.two_depends') THEN SET form = JSON_EXTRACT(form, '$.two_depends'); END IF;
  IF c IS NOT NULL AND logictapcraft_type(c) = 'NULL' THEN SET c = NULL; END IF;
  IF logictapcraft_text(JSON_EXTRACT(form, '$.form')) = 'none' THEN
    RETURN IF(c IS NULL, NULL, logictapcraft_text(JSON_EXTRACT(form, '$.expected')));
  END IF;
  SET kinds = JSON_EXTRACT(form, '$.entries');
  IF c IS NULL OR logictapcraft_type(c) <> 'ARRAY' THEN
    IF logictapcraft_text(JSON_EXTRACT(form, '$.form')) = 'set' OR COALESCE(logictapcraft_text(JSON_EXTRACT(form, '$.explain')), 'true') = 'false' THEN
      RETURN logictapcraft_text(JSON_EXTRACT(form, '$.expected'));
    END IF;
    RETURN logictapcraft_shape_problem(c, logictapcraft_text(JSON_EXTRACT(form, '$.expected')));
  END IF;
  SET n = JSON_LENGTH(c);
  IF logictapcraft_text(JSON_EXTRACT(form, '$.form')) = 'set' THEN
    WHILE i < n DO
      SET e = JSON_EXTRACT(c, CONCAT('$[', i, ']'));
      IF NOT (JSON_CONTAINS(kinds, '"nothing"') AND (logictapcraft_type(e) = 'NULL' OR (logictapcraft_type(e) = 'STRING' AND logictapcraft_text(e) = ''))) THEN
        IF NOT logictapcraft_is_kind(e, kinds) THEN
          SET problem = logictapcraft_entry_problem(e);
          RETURN COALESCE(problem, CONCAT(logictapcraft_text(JSON_EXTRACT(form, '$.each')), ': ', logictapcraft_json(e)));
        END IF;
        IF logictapcraft_is_number(e) AND NOT logictapcraft_is_text_safe_number(e) THEN
          RETURN logictapcraft_text(JSON_EXTRACT(form, '$.text_safe_numbers'));
        END IF;
      END IF;
      SET i = i + 1;
    END WHILE;
    RETURN NULL;
  END IF;
  IF n < JSON_EXTRACT(form, '$.length[0]') OR n > JSON_EXTRACT(form, '$.length[1]') THEN SET ok = FALSE; END IF;
  WHILE ok AND i < n DO
    IF NOT logictapcraft_is_kind(JSON_EXTRACT(c, CONCAT('$[', i, ']')), kinds) THEN SET ok = FALSE; END IF;
    SET i = i + 1;
  END WHILE;
  IF NOT ok THEN
    IF COALESCE(logictapcraft_text(JSON_EXTRACT(form, '$.explain')), 'true') = 'false' THEN
      RETURN logictapcraft_text(JSON_EXTRACT(form, '$.expected'));
    END IF;
    RETURN logictapcraft_shape_problem(c, logictapcraft_text(JSON_EXTRACT(form, '$.expected')));
  END IF;
  -- A pattern's shared regex syntax is the Rule classes' to check.
  IF JSON_CONTAINS(kinds, '"pattern"') THEN RETURN NULL; END IF;
  IF JSON_CONTAINS_PATH(form, 'one', '$.ascending') AND n = 2
     AND logictapcraft_is_number(JSON_EXTRACT(c, '$[0]')) AND logictapcraft_is_number(JSON_EXTRACT(c, '$[1]'))
     AND CAST(logictapcraft_text(JSON_EXTRACT(c, '$[0]')) AS DOUBLE) > CAST(logictapcraft_text(JSON_EXTRACT(c, '$[1]')) AS DOUBLE) THEN
    RETURN logictapcraft_text(JSON_EXTRACT(form, '$.ascending'));
  END IF;
  RETURN NULL;
END$$

-- A non-empty JSON list of data paths.
CREATE FUNCTION `logictapcraft_is_path_list`(p JSON) RETURNS BOOLEAN DETERMINISTIC NO SQL
BEGIN
  DECLARE i INT DEFAULT 0;
  IF p IS NULL OR logictapcraft_type(p) <> 'ARRAY' OR JSON_LENGTH(p) = 0 THEN RETURN FALSE; END IF;
  WHILE i < JSON_LENGTH(p) DO
    IF logictapcraft_type(JSON_EXTRACT(p, CONCAT('$[', i, ']'))) <> 'STRING' OR NOT logictapcraft_is_path(logictapcraft_text(JSON_EXTRACT(p, CONCAT('$[', i, ']')))) THEN
      RETURN FALSE;
    END IF;
    SET i = i + 1;
  END WHILE;
  RETURN TRUE;
END$$

-- What is wrong with a target ('target') or a sub-rule's depends ('depends'), by the catalog's path count, or NULL.
CREATE FUNCTION `logictapcraft_paths_problem`(op_name VARCHAR(50) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin, p JSON, place VARCHAR(10) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin) RETURNS TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin READS SQL DATA
BEGIN
  DECLARE i INT DEFAULT 0;
  DECLARE counts JSON;
  DECLARE expected TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin;
  DECLARE grammar TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT IF(place = 'target', 'each path is source.field: letters, digits, _ and -', 'a non-empty array of data paths (source.field)');
  IF p IS NULL OR logictapcraft_type(p) <> 'ARRAY' OR JSON_LENGTH(p) = 0 THEN
    RETURN IF(place = 'target', 'a non-empty array of data paths', grammar);
  END IF;
  WHILE i < JSON_LENGTH(p) DO
    IF logictapcraft_type(JSON_EXTRACT(p, CONCAT('$[', i, ']'))) <> 'STRING' THEN
      RETURN IF(place = 'target', 'a non-empty array of data paths', grammar);
    END IF;
    SET i = i + 1;
  END WHILE;
  SET i = 0;
  WHILE i < JSON_LENGTH(p) DO
    IF NOT logictapcraft_is_path(logictapcraft_text(JSON_EXTRACT(p, CONCAT('$[', i, ']')))) THEN RETURN grammar; END IF;
    SET i = i + 1;
  END WHILE;
  SELECT JSON_EXTRACT(arguments, CONCAT('$.paths.', place, '.count')), logictapcraft_text(JSON_EXTRACT(arguments, CONCAT('$.paths.', place, '.expected')))
    INTO counts, expected FROM logictapcraft_operator WHERE name = op_name;
  IF counts IS NOT NULL AND NOT JSON_CONTAINS(counts, CAST(JSON_LENGTH(p) AS JSON)) THEN RETURN expected; END IF;
  RETURN NULL;
END$$

-- The first thing wrong with a row as written, "<field>: <what is wrong>", or NULL.
CREATE FUNCTION `logictapcraft_rule_problem`(target TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin, operator_id INT UNSIGNED, criteria TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin, sub_rule JSON) RETURNS TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin READS SQL DATA
BEGIN
  DECLARE op_name VARCHAR(50) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin;
  DECLARE written TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin;
  DECLARE c JSON;
  DECLARE subs JSON;
  DECLARE sub JSON;
  DECLARE sub_operator JSON;
  DECLARE i INT DEFAULT 0;
  DECLARE problem TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin;
  SELECT name INTO op_name FROM logictapcraft_operator WHERE id = operator_id;
  IF op_name IS NULL THEN RETURN NULL; END IF; -- the foreign key refuses it
  -- target: JSON text, a list of data paths as many as the operator reads.
  SET written = REGEXP_REPLACE(COALESCE(target, ''), '^[ \t\n\r\x{0000}\x{000B}]+|[ \t\n\r\x{0000}\x{000B}]+\z', '', 1, 0, 'c');
  IF NOT JSON_VALID(written) THEN
    RETURN CONCAT('target: ', IF(REGEXP_LIKE(written, '^[{\["]', 'c'), 'not valid JSON', 'a non-empty array of data paths'));
  END IF;
  SET problem = logictapcraft_paths_problem(op_name, CAST(written AS JSON), 'target');
  IF problem IS NOT NULL THEN RETURN CONCAT('target: ', problem); END IF;
  -- criteria: JSON text in its operator's notation; NULL, '' and 'null' are no criteria.
  IF criteria IS NOT NULL AND criteria <> '' AND criteria <> 'null' THEN
    SET written = REGEXP_REPLACE(criteria, '^[ \t\n\r\x{0000}\x{000B}]+|[ \t\n\r\x{0000}\x{000B}]+\z', '', 1, 0, 'c');
    IF NOT JSON_VALID(written) THEN RETURN 'criteria: not valid JSON'; END IF;
    SET c = CAST(written AS JSON);
  END IF;
  SET problem = logictapcraft_criteria_problem(op_name, c, NULL);
  IF problem IS NOT NULL THEN RETURN CONCAT('criteria: ', problem); END IF;
  -- sub_rule: each sub-rule's depends, operator and criteria, in the order Rule reads them.
  IF sub_rule IS NULL OR logictapcraft_type(sub_rule) = 'NULL' THEN RETURN NULL; END IF;
  SET subs = IF(logictapcraft_type(sub_rule) = 'OBJECT', JSON_ARRAY(sub_rule), sub_rule);
  IF logictapcraft_type(subs) <> 'ARRAY' THEN RETURN NULL; END IF;
  WHILE i < JSON_LENGTH(subs) DO
    SET sub = JSON_EXTRACT(subs, CONCAT('$[', i, ']'));
    IF logictapcraft_type(sub) <> 'OBJECT' THEN RETURN CONCAT('sub_rule.', i, ': each sub_rule must be an object'); END IF;
    IF JSON_CONTAINS_PATH(sub, 'one', '$.depends') AND JSON_CONTAINS_PATH(sub, 'one', '$.operator_name') THEN
      IF NOT logictapcraft_is_path_list(JSON_EXTRACT(sub, '$.depends')) THEN
        RETURN CONCAT('sub_rule.', i, '.depends: a non-empty array of data paths (source.field)');
      END IF;
      SET sub_operator = JSON_EXTRACT(sub, '$.operator_name');
      IF logictapcraft_type(sub_operator) <> 'STRING' OR NOT EXISTS (SELECT 1 FROM logictapcraft_operator WHERE name = logictapcraft_text(sub_operator)) THEN
        RETURN CONCAT('sub_rule.', i, '.operator_name: not in the catalog: ', logictapcraft_json(sub_operator));
      END IF;
      SET problem = logictapcraft_paths_problem(logictapcraft_text(sub_operator), JSON_EXTRACT(sub, '$.depends'), 'depends');
      IF problem IS NOT NULL THEN RETURN CONCAT('sub_rule.', i, '.depends: ', problem); END IF;
      IF JSON_CONTAINS_PATH(sub, 'one', '$.criteria') THEN
        SET problem = logictapcraft_criteria_problem(logictapcraft_text(sub_operator), JSON_EXTRACT(sub, '$.criteria'), JSON_LENGTH(JSON_EXTRACT(sub, '$.depends')));
        IF problem IS NOT NULL THEN RETURN CONCAT('sub_rule.', i, '.criteria: ', problem); END IF;
      END IF;
    END IF;
    SET i = i + 1;
  END WHILE;
  RETURN NULL;
END$$

-- The history (logictapcraft_rule_history). RuleRepository sets @logictapcraft_change once per save, so the steps
-- of one save (a rule parked past its set's end, the rest shifted and stamped) fold into one row per rule:
-- the rule as the save left it. logictapcraft_history_settle(), called by RuleRepository as the save ends, drops
-- a row the save left identical to the version before it (a rule parked and put back unchanged) and trims.
-- Without a change id (SQL typed by hand) each statement that changes a rule is a row of its own, trimmed at once.

-- Keeps NEW for its rule: the row of this change updated, or one added, kind as given (origin on insert).
CREATE PROCEDURE `logictapcraft_history_keep`(p_rule_id BIGINT UNSIGNED, p_kind VARCHAR(10) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin,
  p_active TINYINT, p_type VARCHAR(64) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin, p_area VARCHAR(128) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin,
  p_sequence SMALLINT UNSIGNED, p_target VARCHAR(1000) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin, p_operator_id INT UNSIGNED,
  p_criteria TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin, p_sub_rule JSON, p_on_fail VARCHAR(10) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin,
  p_on_pass VARCHAR(10) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin, p_reaction JSON, p_pass VARCHAR(255) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin,
  p_fail VARCHAR(255) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin, p_warn VARCHAR(255) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin,
  p_description VARCHAR(2000) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin, p_tags JSON, p_updated_by VARCHAR(255) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin,
  p_updated_at DATETIME, p_created_at DATETIME)
MODIFIES SQL DATA
BEGIN
  INSERT INTO `logictapcraft_rule_history` (rule_id, kind, change_id, active, type, area, sequence, target, operator_id, criteria, sub_rule, on_fail, on_pass, reaction, pass, fail, warn, description, tags, updated_by, updated_at, created_at)
    VALUES (p_rule_id, p_kind, @logictapcraft_change, p_active, p_type, p_area, p_sequence, p_target, p_operator_id, p_criteria, p_sub_rule, p_on_fail, p_on_pass, p_reaction, p_pass, p_fail, p_warn, p_description, p_tags, p_updated_by, p_updated_at, p_created_at) AS h
    ON DUPLICATE KEY UPDATE active = h.active, type = h.type, area = h.area, sequence = h.sequence, target = h.target, operator_id = h.operator_id, criteria = h.criteria, sub_rule = h.sub_rule, on_fail = h.on_fail, on_pass = h.on_pass, reaction = h.reaction, pass = h.pass, fail = h.fail, warn = h.warn, description = h.description, tags = h.tags, updated_by = h.updated_by, updated_at = h.updated_at, created_at = h.created_at;
  IF @logictapcraft_change IS NULL THEN CALL logictapcraft_history_trim(p_rule_id); END IF;
END$$

-- A rule's history trimmed to its origin and its last 50 revisions.
CREATE PROCEDURE `logictapcraft_history_trim`(p_rule_id BIGINT UNSIGNED)
MODIFIES SQL DATA
BEGIN
  DELETE FROM `logictapcraft_rule_history` WHERE rule_id = p_rule_id AND kind = 'revision' AND id < COALESCE((
    SELECT kept.id FROM (SELECT id FROM `logictapcraft_rule_history` WHERE rule_id = p_rule_id AND kind = 'revision'
                         ORDER BY id DESC LIMIT 1 OFFSET 49) AS kept), 0);
END$$

-- The end of one save: each revision it wrote that is the same rule as the version before it is dropped (who
-- and when aside), and every rule it touched is trimmed.
CREATE PROCEDURE `logictapcraft_history_settle`(p_change VARCHAR(64) CHARSET utf8mb4 COLLATE utf8mb4_0900_bin)
MODIFIES SQL DATA
BEGIN
  DECLARE done BOOLEAN DEFAULT FALSE;
  DECLARE touched BIGINT UNSIGNED;
  DECLARE rules CURSOR FOR SELECT DISTINCT rule_id FROM `logictapcraft_rule_history` WHERE change_id = p_change;
  DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = TRUE;
  DELETE FROM `logictapcraft_rule_history` WHERE id IN (SELECT id FROM (
    SELECT c.id FROM `logictapcraft_rule_history` c
      JOIN `logictapcraft_rule_history` b ON b.rule_id = c.rule_id
        AND b.id = (SELECT MAX(e.id) FROM `logictapcraft_rule_history` e WHERE e.rule_id = c.rule_id AND e.id < c.id)
     WHERE c.change_id = p_change AND c.kind = 'revision' AND c.active <=> b.active AND c.type <=> b.type AND c.area <=> b.area AND c.sequence <=> b.sequence AND c.target <=> b.target AND c.operator_id <=> b.operator_id AND c.criteria <=> b.criteria AND CAST(c.sub_rule AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin <=> CAST(b.sub_rule AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin AND c.on_fail <=> b.on_fail AND c.on_pass <=> b.on_pass AND CAST(c.reaction AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin <=> CAST(b.reaction AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin AND c.pass <=> b.pass AND c.fail <=> b.fail AND c.warn <=> b.warn AND c.description <=> b.description AND CAST(c.tags AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin <=> CAST(b.tags AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin) AS unchanged);
  OPEN rules;
  trim_each: LOOP
    FETCH rules INTO touched;
    IF done THEN LEAVE trim_each; END IF;
    CALL logictapcraft_history_trim(touched);
  END LOOP;
  CLOSE rules;
END$$

CREATE TRIGGER `logictapcraft_before_insert` BEFORE INSERT ON `logictapcraft_rule` FOR EACH ROW
BEGIN
  DECLARE problem TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT logictapcraft_rule_problem(NEW.target, NEW.operator_id, NEW.criteria, NEW.sub_rule);
  IF problem IS NOT NULL THEN
    SET problem = LEFT(problem, 128);
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = problem;
  END IF;
END$$

-- An update is checked when it changes what the check reads: the target, the operator, the criteria or the sub-rules
-- (compared as their text, so [1] made [1.0] is a change). A rule moved, stamped or switched on or off keeps what was
-- checked when it was written, so renumbering a long set is not the whole set checked again.
CREATE TRIGGER `logictapcraft_before_update` BEFORE UPDATE ON `logictapcraft_rule` FOR EACH ROW
BEGIN
  DECLARE problem TEXT CHARSET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL;
  IF NOT (OLD.target <=> NEW.target AND OLD.operator_id <=> NEW.operator_id AND OLD.criteria <=> NEW.criteria
          AND CAST(OLD.sub_rule AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin <=> CAST(NEW.sub_rule AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin) THEN
    SET problem = logictapcraft_rule_problem(NEW.target, NEW.operator_id, NEW.criteria, NEW.sub_rule);
  END IF;
  IF problem IS NOT NULL THEN
    SET problem = LEFT(problem, 128);
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = problem;
  END IF;
END$$

-- A new rule's origin: the rule as inserted.
CREATE TRIGGER `logictapcraft_history_origin` AFTER INSERT ON `logictapcraft_rule` FOR EACH ROW
BEGIN
  CALL logictapcraft_history_keep(NEW.id, 'origin', NEW.active, NEW.type, NEW.area, NEW.sequence, NEW.target, NEW.operator_id, NEW.criteria, NEW.sub_rule, NEW.on_fail, NEW.on_pass, NEW.reaction, NEW.pass, NEW.fail, NEW.warn, NEW.description, NEW.tags, NEW.updated_by, NEW.updated_at, NEW.created_at);
END$$

-- A rule changed: a revision, unless nothing of the rule changed (practice_data_id alone, who and when alone) and
-- this save has written it no row yet; once it has, every later step of the save updates that row.
CREATE TRIGGER `logictapcraft_history_revision` AFTER UPDATE ON `logictapcraft_rule` FOR EACH ROW
BEGIN
  IF NOT (OLD.active <=> NEW.active AND OLD.type <=> NEW.type AND OLD.area <=> NEW.area AND OLD.sequence <=> NEW.sequence AND OLD.target <=> NEW.target AND OLD.operator_id <=> NEW.operator_id AND OLD.criteria <=> NEW.criteria AND CAST(OLD.sub_rule AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin <=> CAST(NEW.sub_rule AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin AND OLD.on_fail <=> NEW.on_fail AND OLD.on_pass <=> NEW.on_pass AND CAST(OLD.reaction AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin <=> CAST(NEW.reaction AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin AND OLD.pass <=> NEW.pass AND OLD.fail <=> NEW.fail AND OLD.warn <=> NEW.warn AND OLD.description <=> NEW.description AND CAST(OLD.tags AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin <=> CAST(NEW.tags AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin)
     OR (@logictapcraft_change IS NOT NULL AND EXISTS (SELECT 1 FROM `logictapcraft_rule_history` WHERE rule_id = NEW.id AND change_id = @logictapcraft_change)) THEN
    CALL logictapcraft_history_keep(NEW.id, 'revision', NEW.active, NEW.type, NEW.area, NEW.sequence, NEW.target, NEW.operator_id, NEW.criteria, NEW.sub_rule, NEW.on_fail, NEW.on_pass, NEW.reaction, NEW.pass, NEW.fail, NEW.warn, NEW.description, NEW.tags, NEW.updated_by, NEW.updated_at, NEW.created_at);
  END IF;
END$$

DELIMITER ;

SET SESSION sql_mode = @old_sql_mode;

SELECT 'logictapcraft schema created' AS result;
