---
layout: page
title: Composer builds
---

Some plugins are defined by their `composer.json` alone. The `composer-build` command makes the files of the plugin that come from it, so they can be committed, and adds the dependencies to make a ZIP release:

1. **The files that come from `composer.json`**: a generated `version.php`, and a `composer.json` that declares the plugin as the virtual package `moodle-plugin/COMPONENT`. These can be committed, so the plugin repository is itself the release for Composer.
2. **The ZIP release**: the plugin, plus the production dependencies in `vendor/` that are locked in `composer.lock`, and a generated `thirdpartylibs.xml`. This is what the `--vendor` option adds.

The command modifies the plugin directory in place. Run it on a copy of the plugin, e.g. one prepared for the release, not on your working copy. To leave out development files such as `.github`, use the [clean](Clean.md) command first.

## The composer.json

The commands read these properties:

| Property | Used for |
| --- | --- |
| `type` | Must be `moodle-TYPE` (e.g. `moodle-mod`). Gives the plugin type. |
| `extra.installer-name` | The plugin name. Together with the type it gives the component (e.g. `mod_cms`). |
| `version` | The plugin version, in the form `YYYYMMDD.XX[.YY]`. Written to `version.php` as `YYYYMMDDXX[.YY]`, with XX and YY always 2 digits, as Moodle compares the version as a number: `20261223.0` is `2026122300` and `20261223.9.2` is `2026122309.02`. Composer does not allow leading zeros, so XX and YY are written without them. |
| `authors` | The `@author` lines of `version.php`. Each needs a `name` and an `email`. |
| `extra.copyright` | The `@copyright` line of `version.php`. |
| `extra.maturity` | `alpha`, `beta`, `rc` or `stable`. |
| `require` | The supported Moodle branches and the plugin dependencies, see below. |

```json
{
    "name": "catalyst/moodle-mod_cms",
    "version": "20261223.0",
    "type": "moodle-mod",
    "authors": [{"name": "Marcus Boon", "email": "marcus@catalyst-au.net"}],
    "extra": {
        "installer-name": "cms",
        "copyright": "Catalyst IT",
        "maturity": "stable"
    },
    "require": {
        "symfony/yaml": "^3.4",
        "moodle/lms": ">= 5.3 <= 5.3",
        "moodle-plugin/mod_example": ">= 20261123.0"
    }
}
```

### Supported Moodle branches

The `moodle/lms` requirement must have the form `>= X.Y <= X.Y`. It generates `$plugin->supported`, and `$plugin->requires` from the first release of the lowest branch. The first releases are a list built into the command, so a branch that is not in it (currently 4.1 to 5.0, and 5.3) is rejected.

### Plugin dependencies

Each `moodle-plugin/COMPONENT` requirement becomes an entry of `$plugin->dependencies`. A version constraint is always treated as a minimum version, whatever its operator (`>=`, `^`, ...), because that is all Moodle can express. `*` means any version. Constraints that combine several conditions are rejected.

## composer-build

```bash
moodle-plugin-ci composer-build plugin
```

Generates `version.php` from the properties above, and adds `moodle-plugin/COMPONENT` to the `provide` section of `composer.json` at the plugin version, so other plugins can require this plugin by that name.

An existing `version.php` is not replaced unless `--force` is given. The exception is a `version.php` that is the same as the one that would be generated, so the command can be run again over its own output.

### Adding the dependencies

```bash
moodle-plugin-ci composer-build --vendor plugin
```

With `--vendor` the command also installs the production dependencies that are locked in `composer.lock` into `vendor/`, with `composer install --no-dev`, so the versions that are installed are always the locked ones. It then generates `thirdpartylibs.xml`, replacing any existing one, and replaces any existing `vendor/`. `composer` must be available on the `PATH`.

The hash of `composer.lock` covers the `version` and the `provide` section of `composer.json`, so it changes with every version of the plugin, even when no dependency does. The command makes the hash again with `composer update --lock`, which does not change a package, before it installs. The `composer.lock` of the plugin is changed by that, and nothing else.

The `moodle/lms` requirement only describes the supported Moodle branches, so it is removed from `composer.json` instead of being installed, and `composer.lock` is of the file without it. It is still used to generate `version.php`.

The `thirdpartylibs.xml` lists every production package of `composer.lock` where it is really installed. The name is the package description, falling back to the package name, and the license is the package license, or `Unknown`. A metapackage installs no files, so it has no location. Composer itself is listed too. The packages must be installed inside the plugin directory. As the locked versions are the ones that are installed, it is always the same for the same `composer.lock`.

### Making a new lock

```bash
moodle-plugin-ci composer-build --update-lock plugin
```

When there is no `composer.lock`, or the locked packages are not enough for `composer.json` (a requirement was added or changed), `--vendor` stops with the exit code 3, and `composer.json` is left as it was. It does not resolve anything, as that would give the newest versions. `--update-lock` resolves the dependencies afresh with `composer update --no-dev`, replaces `composer.lock` and `vendor/`, and installs them. It implies `--vendor`. It is the only way that the versions of the dependencies change, so commit the `composer.lock` it makes.

## Example

Prepare a plugin in `plugin` for a commit, and make a ZIP release of it:

```bash
# When composer.json changed: the lock may need to be made again.
moodle-plugin-ci composer-build --force --vendor plugin || [ $? -eq 3 ] && moodle-plugin-ci composer-build --force --update-lock plugin
# The files that came from composer.json are now in plugin, and can be committed. Use a copy for the ZIP release.

cp -r plugin zip-release
moodle-plugin-ci clean zip-release
moodle-plugin-ci composer-build --force --vendor zip-release
# zip-release is now the content of the ZIP release.
```

## Limitations

* Requirements on `moodle-plugin/*` packages are not treated specially by `--vendor` or `--update-lock`: Composer resolves them like any other package.
