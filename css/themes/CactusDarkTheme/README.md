# cactus-dark-theme

## Enabling the bundled theme in Doctis

Set the following in the individual server's `config/config_inc.php`:

```php
$g_css_include_file = 'dark.css';
```

The Doctis stylesheet loads the normal application styles followed by this
theme's overrides. No theme-manager plugin is required for this fixed server
selection. Remove the override or select `default.css` to restore the light
appearance. The `active_theme` setting does not currently select a stylesheet.

This inherited theme does not cover every Doctis-specific component; some
panels and status colours may retain their light styling.

## Original theme documentation

This is a theme for MantisBT 2.x branch. It allows a change to the visual style of the Mantis BT without overriding or changing any files of the Mantis BT installation\*

cactus dark theme does not require any additional javascript to override the default MantisBT theme.

<img src="https://github.com/cactushead/cactus-dark-theme/blob/master/cactus%20dark.png" height="200" alt="cactus dark theme for MantisBT">

## Version

1.01 - Tested with MantisBT 2.22.1

## Prerequisites:

This template requires the MantisThemeManager plugin: https://github.com/cactushead/MantisThemeManager Thanks to original creator Tim Petruski! and fork by Samunosuke.

[Download](https://github.com/cactushead/MantisThemeManager/archive/master.zip)

## Installation:

1. Create the themes folder in the mantis/css directory if it does not yet exist
2. Copy the `cactus dark` folder with all its contents to `<mantis-root>/css/themes/`
3. Access the Management interface in Mantis BT and select **Manage Plugins** tab
4. Install the MantisThemeManager plugin
5. Open the MantisThemeManager configuration interface (click on the name which becomes a link)
6. Choose the theme and apply by clicking the **Change theme** button

## \* Progress Bars

Included in this theme is the styling for using alternative progress bars from the default bootstrap ones.
Please see my [cactus-progress-bars](https://github.com/cactushead/cactus-progress-bars) for full info on how to implement this feature.
