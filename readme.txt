=== PushFeedback – Feedback Widget with Screenshots ===
Contributors: techdocsstudio
Tags: feedback, feedback widget, feedback button, user feedback, bug report
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Feedback widget with a floating button. Visitors rate pages, comment, and send annotated screenshots that land in wp-admin. Two-minute setup.

== Description ==

PushFeedback adds a customizable **feedback widget** to your WordPress site. 

Visitors can rate a page, leave a comment, and attach an annotated screenshot without leaving your site. Feedback appears in your PushFeedback dashboard and on a Feedback page in **wp-admin**.

Works with blogs, documentation sites, WooCommerce stores, membership sites, and client projects. The widget uses your own colors and fonts, so it matches your branding.

**What you get**

* **One-click feedback** - visitors rate a page and optionally leave a message, with no forms to build
* **Annotated screenshots** - visitors highlight and comment on what they saw, so a bug report arrives with visual context
* **Flexible placement** - a floating button, an edge tab, the `[pushfeedback]` shortcode, or a fully embedded form. Add several widgets with different settings if you need them
* **Customize everything** - colors, fonts, button style, layout, labels and messages, with a live preview
* **Read it in wp-admin** - your latest feedback with ratings, screenshots and the source page, and thumbs or stars to spot problem pages
* **Show it only where it helps** - include / exclude URL rules, and an optional or required email field
* **Analytics and integrations** - the PushFeedback dashboard adds a sentiment analytics view and alerts by email, Slack, Jira, Microsoft Teams, webhooks, Zapier or Make

**Free and paid plans**

Every plan includes the same plugin. Plans differ in access to your feedback history, notifications, and management tools.

* **Free** - never expires, no credit card. One website, unlimited feedback collection, and access to feedback from the last 30 days. Your first 25 notifications are emailed as feedback arrives, to one address. After that PushFeedback sends a monthly summary.
* **Paid plans** - access to all your feedback and an email for every entry, to as many as three addresses, plus archiving and export, the analytics view, and notifications to Slack, Jira, Microsoft Teams, webhooks, Zapier and Make.
* **Unlimited** - everything in the paid plans across unlimited websites and with seats for your teammates, plus AI reports that summarize recurring themes and API and MCP access.

See the [PushFeedback pricing page](https://pushfeedback.com/pricing) for current plans.

**External services**

This plugin relies on [PushFeedback](https://pushfeedback.com), a third-party service, to store and manage feedback entries. A PushFeedback account is required.

Data submitted through the widget is sent to pushfeedback.com.

The plugin also contacts PushFeedback to verify your project ID, load your project configuration, list your feedback entries on the wp-admin Feedback page, and update your project's site URL and email notification settings when you edit them.

Those requests use an API key stored in your WordPress database. The key is created automatically when you connect.

* [Terms of service](https://pushfeedback.com/terms)
* [Privacy policy](https://pushfeedback.com/privacy)

By default the widget uses your theme's font and makes no other third-party requests.

If you disable **Use theme font**, the widget loads the Inter font from Google Fonts. See the [Google privacy policy](https://policies.google.com/privacy).

If you enable spam protection in your PushFeedback project settings, the widget loads Google reCAPTCHA, subject to the same Google policies.

The bundled widget library is the [`pushfeedback` npm package](https://www.npmjs.com/package/pushfeedback), MIT licensed.

== Installation ==

1. Install and activate the plugin.
2. Go to the PushFeedback menu in wp-admin.
3. Click **Connect to PushFeedback** and create a free account (or log in). You are sent back to WordPress automatically.
4. Done. The feedback button is live on your site. Already have a project? Use "I already have a project ID" instead.

== Frequently Asked Questions ==

= How do I add a feedback button to WordPress? =

Install the plugin, connect a free PushFeedback account, and the floating feedback button is live on every page. No code needed. To place the button inside a page or post instead, use the `[pushfeedback]` shortcode.

= Can visitors send screenshots with their feedback? =

Yes. Visitors click "Take a screenshot", capture the page, and can highlight and annotate the image before sending. The screenshot arrives attached to the entry, so you get visual feedback rather than a description. You can turn screenshots off in the settings.

= How do I add a "Was this page helpful?" button? =

That is the widget's default rating question. Leave the rating on thumbs up / down and visitors see "Was this page helpful?" when they open the widget. You can reword it, or switch to a five-star rating, in the settings.

= Can I put the feedback button inside a page instead of floating? =

Yes. Use the `[pushfeedback]` shortcode anywhere. Add `embedded="true"` to render the form inline, and override any widget option per instance, for example `[pushfeedback button_text="Report a docs issue" modal_position="sidebar-right"]`.

= Can I use more than one widget on the same site? =

Yes, each with its own settings. Run the floating button across your documentation and an embedded form on your contact page, or point a widget at a different project with `[pushfeedback project="<OTHER_PROJECT_ID>"]`. Shortcode widgets work even with the floating button turned off.

= Can I show the widget only on certain pages? =

Yes. The settings take include and exclude URL rules: list a fragment such as `/docs/` to show the widget only on matching pages, or `/checkout/` to keep it off them. Leave both empty to show it everywhere.

= Does it work with page builders like Elementor or Divi? =

Yes. The floating button is added in the site footer, independently of how a page's content is built, so it works with the block editor, Elementor, Divi, Beaver Builder and classic themes. The shortcode works anywhere shortcodes are supported.

= Does it work with WooCommerce? =

Yes. The widget runs on any WordPress site, including WooCommerce stores, and the URL rules let you collect customer feedback on product pages while keeping the widget off cart and checkout.

= Can I change the widget's colors and text? =

Yes. Colors, button style and position, rating mode, and every text string in the widget (titles, placeholders, messages) are editable in the settings, with a live preview that updates as you type.

= Does the widget support dark mode? =

Yes. The widget switches to its dark palette when an ancestor element carries `data-theme="dark"`, usually the `<html>` tag. If your theme already sets that attribute when a visitor picks dark, the widget follows it and there is nothing to do.

Otherwise add it from your child theme's `functions.php`:

`add_filter( 'language_attributes', function ( $output ) { return $output . ' data-theme="dark"'; } );`

That forces dark for everyone, because PHP runs on the server and cannot see the visitor's system preference. See [the WordPress guide](https://docs.pushfeedback.com/installation/wordpress) for how to change individual dark colors.

= Is there a free plan? =

Yes. The free plan never expires, needs no credit card, and lets you collect unlimited feedback on one website. You can access feedback from the last 30 days in wp-admin and your dashboard.

What changes is how feedback is delivered: after your first 25 email notifications, PushFeedback sends a monthly summary instead. Paid plans include access to all your feedback, archiving, export, and analytics, along with Slack, Jira, Microsoft Teams, webhooks, Zapier and Make. See the [PushFeedback pricing page](https://pushfeedback.com/pricing).

= Can I get an email when someone sends feedback? =

Yes. Under **Notifications** in the PushFeedback settings you can turn these emails on or off and choose who receives them. Connecting a new site turns it on and sends to your account address, so the first entry reaches you without any setup.

The free plan sends to one address. Paid plans send to three. Other integrations are configured in the [PushFeedback dashboard](https://pushfeedback.com).

= Where is my feedback stored, and for how long? =

Feedback entries are stored in your PushFeedback account, not in your WordPress database. You can read the latest entries on the Feedback page in wp-admin, and disconnecting or uninstalling the plugin never deletes them.

= Is it GDPR-friendly? =

The widget collects only what the visitor submits: their message, an optional rating, an optional email address, and an optional screenshot.
You can enable a privacy-policy consent checkbox in the widget settings.
By default no third-party fonts or scripts load in the visitor's browser. See the [PushFeedback privacy policy](https://pushfeedback.com/privacy).

= Can I use it without a PushFeedback account? =

No. The plugin is a connector for the PushFeedback service, and entries are stored in your PushFeedback account. The free plan takes about two minutes to set up.

= Can visitors scroll before capturing a screenshot? =

Yes, by default. Visitors scroll to the area they want, then capture it. To capture the current view directly, turn off **Let visitors scroll before taking a screenshot** under Behavior, or use `[pushfeedback screenshot_positioning="false"]` for a single shortcode. Embedded forms always show this step. Customize the instructions and capture/cancel labels under Text.

== Screenshots ==

1. The feedback button on a page: visitors rate the page, comment, and attach a screenshot without leaving it.
2. The modal can also open as a full-height sidebar: pick the position that fits your theme.
3. Visitors highlight and annotate their screenshot, so you see exactly what they saw.
4. Feedback in wp-admin: ratings, messages, screenshots, and the page each entry came from.
5. Settings with a live preview: colors, position, and text update as you type.

== Changelog ==

= 1.0.5 =
* Update the bundled pushfeedback widget to 0.1.89, with improved screenshot capture and annotation.
* Let visitors scroll before taking a screenshot from any button, including the floating button. On by default for new installs and sites that never saved this setting; turn it off under Behavior.
* Rename the screenshot button to "Take a screenshot" and the positioning capture button to "Capture" by default.

= 1.0.4 =
* Update the bundled pushfeedback widget to 0.1.87.
* Add an optional page-positioning step before screenshots from inline buttons, with customizable instructions and button labels.
* Verify compatibility with WordPress 7.2 RC4.

= 1.0.3 =
* Show the feedback history window reported by PushFeedback, including when all entries are hidden.
* Clarify that Free includes access to the last 30 days and paid plans restore access to all retained feedback.
* Refresh cached feedback after upgrading the plugin so the new access state is fetched.
* Refresh updated plugin assets using the release version.

= 1.0.2 =
* Confirmed compatibility with WordPress 7.1.

= 1.0.1 =
* Notifications: a Notifications step in the settings, with an on/off switch and the address feedback is emailed to. Connecting a site now turns email on and sends to your account address.
* The Feedback page no longer reports a paging error as a rejected API key, and falls back to the first page when entries are removed while you are reading a later one.
* Reconnecting to a different project no longer carries the previous project's notification settings across, and pasting a project ID clears an API key that belonged to another project.
* Disconnecting keeps your widget customization, and clears the caches it used to leave behind. Uninstalling now cleans every site on a multisite network.
* Dropped ~830 KB of unused vendored widget builds from the package.
* Accessibility: the layout checkboxes announce the setting they control instead of six identical "Enabled" labels.
* Corrected the free plan description throughout: feedback is unlimited on every plan, and the 25 is a lifetime email-notification allowance.

= 1.0.0 =
* Initial release: one-click connect, paste-a-project-ID fallback, floating feedback button, full widget customization (essentials plus advanced appearance, layout and text options), URL include/exclude rules, the `[pushfeedback]` shortcode with embedded mode, a wp-admin feedback list, and admin-bar-aware widget positioning for logged-in viewers.
