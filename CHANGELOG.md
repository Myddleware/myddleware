# Changelog

## 4.4.1

### Upgrading from 4.4.0-1: update the files before running the upgrade command

The upgrade command of version 4.4.0-1 contains a bug: it updates the files, then stops at the step "Update database..." with this error:

```
Class "App\Manager\Application" not found
```

To avoid it, update the files yourself first, so that the upgrade command runs with the fixed code. From the Myddleware directory:

1. Back up your database and stop the scheduled jobs. Check that no task is running.
2. Update the files, the vendors and the cache. If your instance follows a specific branch, use `git pull origin <branch>`.

   ```
   git pull
   composer install --ignore-platform-reqs
   rm -rf var/cache/*
   ```

3. Run the upgrade. It updates the database and builds the assets.

   ```
   php bin/console myddleware:upgrade
   ```

4. Check that it ends with "Myddleware has been successfully updated", then restart the scheduled jobs.

The two versions displayed in the final message can be identical, because the files were already updated in step 2.

#### If you already ran the upgrade command and got the error

The files are updated but the database is not, and the failed upgrade task is still open. It can block the next tasks ("another task running").

1. Delete the cache: `rm -rf var/cache/*`
2. Close the failed task in the database:

   ```sql
   UPDATE job SET status = 'End', end = NOW() WHERE status = 'Start' AND param = 'upgrade';
   ```

3. Run `php bin/console myddleware:upgrade` again.

### Formulas: check them before the upgrade

The formulas of the rules and the conditions of the workflows are no longer executed as PHP code. They use a dedicated language, which can't access the files, the system or the network of the server.

The upgrade converts the existing formulas and saves the previous ones in the table `formula_backup`. The formulas which can't be converted (e.g. assigning a variable inside an expression, or calling a function which is not allowed) are not changed: their documents are in error until the formula is corrected.

1. Once the files are updated, display the changes without modifying the database, and look at the formulas marked `MANUAL`:

   ```
   php bin/console myddleware:convert-formulas --dry-run
   ```

2. If you use your own PHP functions in the formulas, add them to the parameter `formula_extra_functions` in `config/services.yaml` before the upgrade. They are not checked: never add a function which gives access to the files, the system or callbacks.
3. If you don't use `myddleware:upgrade` or the Doctrine migrations, convert the formulas with `php bin/console myddleware:convert-formulas`.
4. Rewrite the `MANUAL` formulas after the upgrade. The most common case is a variable assigned to read a record:

   ```
   Before: ($data = json_decode(getRecord("6", "Accounts", "name", {account_id}))) ? $data->name : ""
   After:  getRecord("6", "Accounts", "name", {account_id})?.name ?? ""
   ```

To put the previous formulas back: `php bin/console myddleware:convert-formulas --restore`.

If you override `DocumentManager::changeFormula()`, it now receives the formula of the rule (`{field}`), not the PHP code (`$field`). The method `isVariableRequested()` has been removed.

### Database migrations

`myddleware:upgrade` runs these two migrations. Both can be run again safely:

- `Version20261228120000`: changes the indexes of the table `document` for the search by creation date. It can be long on a big table, and it can't be reverted.
- `Version20261228130000`: converts the formulas and saves the previous ones in the table `formula_backup`. Reverting it puts the previous formulas back.

If you don't use `myddleware:upgrade`, run them with `php bin/console doctrine:migrations:migrate`.

### Added

- Formulas: an invalid formula (syntax, function not allowed, misspelled or unselected field) is refused when it is entered, with the reason, in the rules and in the workflow conditions. The closest field name is suggested. An old formula which isn't modified doesn't prevent the rule from being saved. The syntax is described in the formula editor.
- Formulas: most PHP functions can be used, e.g. `str_replace` and `preg_replace`, which didn't work before. The functions which give access to the files, the system, the network or the configuration, or which use a callback (e.g. `array_map`), are refused.
- Formulas: a formula can be written on several lines, with variables, conditions (`if`, `elseif`, `else`), comments and `return`. The simple formulas, without `return`, work as before. Loops are not available.

  ```
  $account = getRecord("6", "Accounts", "name,country", {account_id});
  if ($account?.country == "FR") {
    return $account.name ~ " (France)";
  }
  return $account?.name ?? "";
  ```

- Formulas: arrays, e.g. `{country} in ["FR", "BE"]`, properties of a record, e.g. `getRecord(...)?.name`, and the function `isEmpty`.
- Webhooks: Myddleware can receive events sent by an application. The command `myddleware:webhook-url` displays the webhook URL of each compatible connector.
- Zoom connector (source only).
- Eventbrite connector: billing, shipping, work and home addresses.
- Formula function `generateError`, to put a document in error with a custom message.
- Command `myddleware:deleterecord`, to create the deletion documents of a list of source ids (`--file` to read them from a file, `--dry-run` to simulate). The documents are sent by the next synchronisation of the rule.
- Command `myddleware:convert-json-data`, to convert old serialized data into JSON.
- System settings: maximum document search time (20 seconds by default). A search that takes longer is stopped and a message asks the user to add filters.

### Changed

- Formulas: new syntax, e.g. `{firstname} ~ " " ~ {lastname}`. The previous one, `{firstname}." ".{lastname}`, is still accepted. The rule templates use the new syntax.
- Document data are now stored directly as JSON. Data saved by version 4.4.0-1 are still readable.
- Salesforce connector: `RecordTypeId` is available as a duplicate field on the module Account.
- Docker: the Apache module `rewrite` is enabled.
- Documents: the modification date, removed in version 4.4, is replaced by the creation date in the document list, the document page and the search filters.
- Rule detail page: the field mapping tab is now a table organised like the rule edit page, with the target field first, then the source fields, the formula and the comment.

### Fixed

- Formulas: the braces and square brackets in the texts were removed or replaced, e.g. `"a}b"`, `'{"code": 1}'` or the pattern `"/^[0-9]{5}$/"`. Between double quotes, `"{name}"` is replaced by the field in both syntaxes; write `"\{name}"` to display it.
- Formula functions `getRecord` and `getRecords`: when the connection to the application fails, the document is in error instead of being sent with an empty value. The value is still empty when the record isn't found.
- Formula functions `getRecord` and `getRecords`: a value containing a comma, e.g. `Smith, John`, was never found. With several search fields, write the values in an array: `getRecord(4, "Contacts", "email", [{name}, {city}], "name,city")`. If the number of fields and values is different, the document is in error.
- Formulas: an invalid formula made the next formulas of the same task fail.
- Upgrade command: the database update failed because of missing classes.
- Upgrade command: `composer install`, `yarn install` and `yarn build` were stopped after 60 seconds, which left the interface without its assets on a slow server. They are no longer limited, and `git pull` is limited to 10 minutes.
- Upgrade command: a PHP fatal error was displayed at the end, even when the upgrade was successful.
- Upgrade command: the exit code is now 0 when the upgrade is successful and 1 when it fails or can't start. It was always an error before, except when the upgrade couldn't start.
- Notification email: the numbers of documents sent, in error, open and cancelled were always 0.
- Document list and document page: errors caused by the modification date removed in version 4.4.
- Document page: the date in the history table is now labelled "Date of reference".
- Rule simulation: fields using the formula function `lookup` were always empty. The simulation now returns the related record ID, including for a rule being created and for a lookup to a rule in the opposite direction.
- Rule simulation: when a formula fails, the error message is displayed instead of an empty field.
- Document list: searches are faster on large databases, the documents are no longer counted beyond the maximum number of results. The indexes of the table `document` are also changed by the upgrade: this step can be long on a big table.
- Document list: the sort field sent by the browser was added to the SQL query without any check.
- System settings: the table settings could be saved by any logged-in user. This is now restricted to administrators.
