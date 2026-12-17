# WordPress Scrubber

> This WordPress plugin provides a command-line interface for scrubbing sensitive user and comment data from a WordPress installation.

[![Support Level](https://img.shields.io/badge/support-beta-blueviolet.svg)](#support-level) [![GPLv2 License](https://img.shields.io/github/license/10up/wp-scrubber.svg)](https://github.com/10up/wp-scrubber/blob/develop/LICENSE.md)

## Installation

1. Clone or download the plugin files into your WordPress plugins directory.
   ```
   wp plugin install https://github.com/10up/wp-scrubber/releases/latest/download/wp-scrubber.zip --activate
   ```
   1. Note: A git checkout needs `composer install --no-dev` to install the dependencies.
   1. Note: If on WordPress VIP, the plugin should be added to the `/client-mu-plugins` directory.
2. Activate the plugin through the WordPress admin interface or via WP-CLI.
3. Set the `WP_ENVIRONMENT_TYPE` to `local` or `staging`.

## Usage

The plugin provides a WP-CLI command called `wp scrub all` that will scrub all user and comment data from the WordPress database. This command can only be run on non-production environments, unless overridden with `wp_scrubber_allow_on_production`. You can also run `wp scrub users` or `wp scrub comments` to scrub only the default user or comment data. When a JSON config is used, through `--config` or `wp-content/wp-scrubber.json`, both commands also apply every rule in the config. Pass `--ignore-config` to skip the config.

To use the command, open up your terminal and navigate to your WordPress installation. Then run the following commands:

```
wp scrub all
wp cache flush
```

When creating an export for local development, best practice is to export a scrubbed database from a lower environment:
 * Copy production into a lower environment (staging, develop, preprod, etc...)
 * Scrub the data on the lower environment with the `wp scrub all` command.
 * Export the scrubbed database.

If administrators will be scrubbed, their logins are listed in a warning first.

Note: On WordPress VIP, scrubbing commands will occur automatically when copying from production to a lower environment.

## Scrubbed Data

### Users

 * All exisiting passwords are replaced with a random password.
 * Email, user_login and display_name are replaced with dummy values.
 * User meta `description` and `session_tokens` are emptied, and `_application_passwords`, `community-events-location` and `_new_email` are deleted.
 * The `admin_email` option is set to `admin@example.com`, and `new_admin_email` and `adminhash` are deleted. On multisite this runs on every site, the network `admin_email` is replaced, `network_admin_hash` is deleted, and `registration_log` and `signups` are emptied.

To only scrub users run the following command:

```
wp scrub users
```

### Comments

 * Comment and Comment Meta tables are completely emptied.
 To only scrub comments run the following command:

```
wp scrub comments
```

On a multisite, to scrub comments across all the sites you can run the following commands:

```
wp site list --field=url | xargs -n1 -I % wp --url=% scrub comments
wp site list --field=url | xargs -n1 -I % wp --url=% cache flush
wp cache flush --network
```

## Verify a Scrub

After a scrub, run `wp scrub verify` to check that no unscrubbed data is left. It runs the same rules as `wp scrub all`, including the JSON config, as a read-only check. It writes nothing, does not prompt and does not fire `wp_scrubber_before_scrub` or `wp_scrubber_after_scrub`.

```
wp scrub verify
wp scrub verify --format=json
```

It lists each rule with the number of rows that still hold unscrubbed data. It exits with an error when any rule has rows left or a count query fails, for example because a table or column in the config does not exist, and with success when all are 0. With `--format=json` the success message is left out, so the output stays valid JSON. In the JSON, `rows` is a number, `"not checked"` or `"error"`.

On a multisite, it checks comments on the current site only, like `wp scrub comments`. Run it with `--url` for each site, as with the scrub:

```
wp site list --field=url | xargs -n1 -I % wp --url=% scrub verify
```

It takes the same `--allowed-domains`, `--allowed-emails`, `--config` and `--ignore-config` options as `wp scrub all`. Use the same values as the scrub, or users kept by the scrub are reported as left.

What counts as left:
 * Users: users the scrub does not keep (allowed domains and emails) whose email is not the dummy email the scrub writes for their ID. When the config changes `user_email`, verify cannot tell allowed users from other users, so the users row shows `not checked`.
 * User meta `first_name`, `last_name` and `nickname`: rows of existing users that do not hold the dummy value the scrub writes for their user.
 * Emptied user meta: rows that are not empty. Replaced `admin_email` options and network meta: rows that are not `admin@example.com`.
 * Deleted meta keys and options, `remove` meta fields and options (including `%` patterns), post types with `delete`, emptied tables and `truncate_tables`: rows that still exist.
 * `remove` fields and columns: rows that are not empty. `replace` fields, meta fields, columns and options: rows that do not hold the replacement value.
 * `clear_fields` options: options where a listed field is not empty.
 * `faker` rules write random values, so they cannot be checked and are listed as `not checked`.
 * Users columns and user meta keys that a config `user_data` rule also writes are checked only against the config rule, because it runs after the default scrub.

Options that WordPress or a plugin creates again when a page loads, such as `widget_%` or `_transient_%`, can show as left after a `remove` rule.

Verify skips the default checks for options that a config `options` rule names. It does not match `%` patterns in those names.

## CLI Arguments

 * `--allowed-domains` - Comma separated list of email domains. Any WordPress user with this email domain will be ignored by the scrubbing scripts. `10up.com`, `get10up.com`, and `fueled.com` are ignored by default.
   * ex: `wp scrub all --allowed-domains=example.com,example.net`
 * `--allowed-emails` - Comma separated list of email addresses. Any WordPress user with this email will be ignored by the scrubbing scripts.
   * ex: `wp scrub all --allowed-emails=user1@example.com,user2@example.com`
 * `--ignore-size-limit` - Ignore the database size limit.
   * ex: `wp scrub all --ignore-size-limit`
 * `--config=<file>` - Path to the JSON config file. A relative path is relative to `wp-content/`. An absolute path is used as is.
   * ex: `wp scrub all --config=/path/to/rules.json`
 * `--ignore-config` - Do not use the `wp-scrubber.json` file in `wp-content/`.
   * ex: `wp scrub all --ignore-config`
 * `--ignore-db-errors` - Ignore scrubbing errors during runtime.
   * ex: `wp scrub all --ignore-db-errors`
 * `--dry-run` - List the tables, columns, meta keys and options a scrub would change, with row counts. Nothing is written and no values are shown. Works with the default scrub and with the JSON config. A count that fails, for example because a table does not exist, shows as `error`.
   * ex: `wp scrub all --dry-run`
 * `--format` - Output format of the dry run report, `table` or `json`. Ignored without `--dry-run`.
   * ex: `wp scrub all --dry-run --format=json`

## Database Size Limit
WP Scrubber includes a database size limit of 2GB. This limit exists as a failsafe to prevent the scrubbing action from taking effect on large sites, unless the developer chosen to ignore the warning.

The core plugin is very quick and scales based on the number of users which need to be scrubbed. However, because there are additional hooks and filter which projects are encouraged to extend, cvustom queries which loop through post or postmeta can slow down the scrub operation considerably.

You can adjust the default size limit with `wp_scrubber_db_size_limit`.

## Extensibility

WP Scrubber includes several filters and actions which allows developers to hook into the scrubbing process and add their own rules.

### How can I add my own scrubbing rules?

Additional scrubbing commands can be added before or after the default commands with `wp_scrubber_before_scrub` and `wp_scrubber_after_scrub`.

### How do I allow this on production environments?

WP Scrubber uses `wp_get_environment_type()` to ensure it is not accidentally run on a production environment. By default, unless `WP_ENVIRONMENT_TYPE` is defined, WordPress will assume all environments are production environments.

It is encouraged that `WP_ENVIRONMENT_TYPE` be updated to `local` and `staging`, however if you do indeed need to run on production you can add a filter to `wp_scrubber_allow_on_production`, changing the value to `true`.

### How can I change which users are scrubbed?

In addition to CLI arguments, three filters are available to developers

1. `wp_scrubber_allowed_email_domains` - Allows for ignoring users based on their email domain. By default, `10up.com`, `get10up.com`, and `fueled.com` are ignored.
2. `wp_scrubber_allowed_emails` - Allows for ignoring specific users based on their full email address. Helpful if you want to save certain users from an organization, but not all of them.
3. `wp_scrubber_should_scrub_user` - If you conditions are more complex, you can use this filter to check each user individually.

## PII

WP Scrubber scrubs PII based on where WordPress core stores data (users, comments, standard user/comment meta keys). It does not have knowledge of PII stored by third party plugins. Even when using this tool you should audit your database for third party PII.

## JSON Configuration
WP Scrubber also includes the option to configure scrubbing rules using a JSON configuration file. This allows for more detailed and flexible scrubbing rules for post types, taxonomies, options, user data, custom tables, and truncating tables.
To use the JSON configuration, create a `wp-scrubber.json` file in the `wp-content` directory of your WordPress installation. The plugin will automatically detect and use this file for scrubbing rules.
When the plugin uses a config file, it first runs the default user and comment scrub, then the config rules.

Unknown keys are rejected at every level of the config, so a typo in a key is reported as an error.

### JSON Configuration Structure

#### Post Types
Define which post types and their associated fields and meta fields to scrub.

```json
{
  "post_types": [
    {
      "name": "post",
      "fields": [
        { "name": "post_title", "action": "faker", "faker_type": "sentence" }
        // More fields...
      ],
      "meta_fields": [
        { "name": "meta_key_name", "action": "replace", "value": "new value" }
        // More meta_fields...
      ]
    },
    // More post_types...
  ]
}
```

- `name`: The post type (e.g., post, page).
- `action`: Set to `delete` to delete every post of this type. A rule with `delete` cannot also have `fields` or `meta_fields`.
	- Deletes the posts, their revisions and autosaves, their post meta, their comments and comment meta, and all their term relationships, in batches of 1000.
	- The post type and its taxonomies should be registered (their plugin active) when `wp scrub` runs. Otherwise term counts for unregistered taxonomies are not recounted, and the command prints a warning.
	- Runs raw SQL, like the rest of the scrubber. It fires no WordPress hooks, so plugins such as search sync or CRM integrations do not react, and it does not touch files.
	- Attachments that belong to a deleted post are kept and become unattached. Other child posts are kept.
	- `attachment` is rejected. Deleting media rows in SQL would leave the files behind, and deleting the files could reach a production bucket the copy shares.
	- Recounts the affected terms with SQL. It counts published posts of the post types the taxonomy is registered for, like WordPress core, but ignores the `update_post_term_count_statuses` filter and custom `update_count_callback` functions.
- `fields`: Fields to scrub within the post type.
	- `name`: Field name.
	- `action`: Scrubbing action (`faker`, `replace`, `remove`).
	- `faker_type`: Type of fake data from Faker (e.g., `sentence`).
	- `value`: Replacement value for `replace` action.
- `meta_fields`: Post meta fields to scrub.
	- `name`: Meta key.
	- `action`, `faker_type`, `value`: As described above.

#### Taxonomies
Define taxonomies and their terms and meta fields to scrub.

```json
{
  "taxonomies": [
    {
      "name": "category",
      "fields": [
        { "name": "name", "action": "faker", "faker_type": "sentence" }
        // More fields...
      ],
      "meta_fields": [
        { "name": "meta_key_name", "action": "replace", "value": "new value" }
        // More meta_fields...
      ]
    },
    // More taxonomies...
  ]
}
```

- `name`: Taxonomy name.
- `fields`: Fields to scrub within the terms.
	- `name`, `action`, `faker_type`, `value`: As described above.
- `meta_fields`: Term meta fields to scrub.
	- `name`, `action`, `faker_type`, `value`: As described above.

#### Options
Define WordPress options to scrub.

```json
{
  "options": [
    { "name": "admin_email", "action": "faker", "faker_type": "email" }
    // More options...
  ]
}
```

- `name`: Option name. A name that contains `%` is a SQL LIKE pattern, for example `%api_key%`. `%` is the only wildcard. `_` matches a literal underscore.
- `action`, `faker_type`, `value`: As described above.
- `clear_fields`: An action that keeps the option and sets the keys in `fields` to an empty string at any depth inside a serialized or JSON option value. A serialized `stdClass` is supported like an array. Other objects are skipped with a warning and stay unchanged. An option is only rewritten when a key was cleared.
- `fields`: Required array of keys with `clear_fields`, and not allowed with any other action.

```json
{ "name": "my_settings", "action": "clear_fields", "fields": [ "api_key" ] }
```

#### User Data
Define user data fields to scrub.

```json
{
  "user_data": {
    "fields": [
      { "name": "user_email", "action": "faker", "faker_type": "email" }
      // More fields...
    ],
    "meta_fields": [
      { "name": "meta_key_name", "action": "replace", "value": "new value" }
      // More meta_fields...
    ]
  }
}
```

- `fields`: Fields to scrub within the user.
	- `name`, `action`, `faker_type`, `value`: As described above.
- `meta_fields`: User meta fields to scrub.
	- `name`, `action`, `faker_type`, `value`: As described above.

#### Custom Tables
Define custom tables and columns to scrub. Write the table name with the base prefix of the site, for example `wp_custom_table_name`. On multisite it maps to the prefix of each site. A table that no site has stops the scrub and fails `wp scrub verify`.

```json
{
  "custom_tables": [
    {
      "name": "wp_custom_table_name",
      "primary_key": "id",
      "columns": [
        { "name": "column_name", "action": "faker", "faker_type": "name" }
        // More columns...
      ]
    },
    // More custom_tables...
  ]
}
```

- `name`: Custom table name.
-  `primary_key`: Primary key column name.
- `columns`: Columns within the custom table to scrub.
	- `name`, `action`, `faker_type`, `value`: As described above.

On multisite, a table that does not exist on a site is skipped for that site.

#### Truncate Tables
List tables to be entirely truncated. Write each table name with the base prefix of the site, for example `wp_table_to_truncate`. On multisite it maps to the prefix of each site.

```json
{
  "truncate_tables": [
    "wp_table_to_truncate"
    // More tables to truncate...
  ]
}
```

- `truncate_tables`: List of table names to truncate.

On multisite, a table that does not exist on a site is skipped for that site.

### Scrubbing Actions
- `action`: Defines the scrubbing action (`faker`, `replace`, `remove`).
- `faker_type`: Specifies the type of fake data (e.g., `name`, `email`) when using the `faker` action.
- `value`: For the `replace` action, the specific value to replace the original data.

### Full Example
See a full example JSON config at [`/config-example`](/config-example.json).



## Definition of Beta

10up considers this tool production ready for 10up projects. Publicly we define it as beta because we are wary of people relying on this tool solely when third party software can store PII in unknown locations.

## Support Level

**Beta:** This project is quite new and we're not sure what our ongoing support level for this will be. Bug reports, feature requests, questions, and pull requests are welcome. If you like this project please let us know, but be cautious using this in a Production environment!

## Like what you see?

<p align="center">
<a href="http://10up.com/contact/"><img src="https://10up.com/uploads/2016/10/10up-Github-Banner.png" width="850"></a>
</p>
