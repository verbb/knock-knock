# Installation & Setup

You can install Knock Knock via the plugin store, or through Composer.

## Craft Plugin Store

To install **Knock Knock**, navigate to the _Plugin Store_ section of your Craft control panel, search for `Knock Knock`, and click the _Install_ button.

## Composer

You can also add the package to your project using Composer and the command line.

1. Open your terminal and go to your Craft project:
```shell
cd /path/to/project
```

2. Then tell Composer to require the plugin, and Craft to install it:
```shell
composer require verbb/knock-knock && php craft plugin/install knock-knock
```

## First Steps

Knock Knock doesn't protect anything until you turn it on. Go to **Knock Knock → Settings → Access** and set a password, then turn on **Protect Site** under **Protection**. [Protecting a Site](../feature-tour/protecting-a-site.md) walks through this and how to check it's working.
