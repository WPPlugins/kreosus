=== Kreosus ===
Contributors: kreosus
Tags: membership, donations, supporters, paywall, login
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.2.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Support buttons, badges and creator cards from Kreosus, Sign in with Kreosus, and posts only your Kreosus supporters can read.

== Description ==

Kreosus is a membership and crowdfunding platform for creators. This plugin connects a WordPress site to a creator's Kreosus page.

* **Support button, badge and creator card.** Blocks and shortcodes that show your Kreosus page on your site. Kreosus links in posts become creator cards.
* **Sign in with Kreosus.** Supporters sign in with their Kreosus account. The plugin links a WordPress account to a Kreosus account by the Kreosus user id, never by email address.
* **Supporters only.** Choose who can read a whole post, or a part of it, with the same choices as a Kreosus post: active supporters, all supporters including past ones, or a schedule of up to four stages (for example Gold for a week, then all supporters, then everyone). Everyone else sees a teaser with a Support button and a Sign in button. Kreosus decides who may read, so the site and your Kreosus page always agree.
* **Post sharing (optional).** Published posts also appear on your Kreosus page with a link back, for the same readers.

= Shortcodes =

* `[kreosus_button creator="name" lang="tr|en"]` shows the support button.
* `[kreosus_badge creator="name" type="support|supporters|goal" lang="tr|en"]` shows a badge.
* `[kreosus_card creator="name" post="123" lang="tr|en"]` shows the creator card, or a public post.
* `[kreosus_gate tier="tier id|tier name"]...[/kreosus_gate]` shows the enclosed content only to supporters of that tier or a higher one. Without `tier` it is for active supporters. `[kreosus_gate visibility="all_supporters"]` includes past supporters.
* `[kreosus_login]` shows the Sign in with Kreosus button.

Without `creator`, the connected creator is used.

= What stays public =

Titles, teasers, manual excerpts, featured images and files in the media library stay public. A search does not match the text of a gated post. People who can edit a post always see it.

== Installation ==

1. Install and activate the plugin.
2. Open Settings > Kreosus and click "Connect with Kreosus". Sign in on Kreosus with your creator account and approve the site. Kreosus sends you back and Sign in with Kreosus starts to work. No API key is needed. The Status panel at the top shows what is set up and what still needs action.
3. Turn on "Create an account on this site" if supporters without an account here should be able to sign in, and choose the role new accounts get (only roles that cannot write posts are offered).
4. To show your posts on your Kreosus page too, turn on "Share published posts to my Kreosus page" and approve that on Kreosus.
5. The Users screen shows who linked a Kreosus account. An administrator can unlink an account on that user's profile page.

== Frequently Asked Questions ==

= Does the plugin read my supporters' email addresses? =

Only while "Create an account on this site" is on, and only for the new account. Kreosus then asks the supporter to share their email address, and they can refuse. Accounts are never matched by email address.

= I used version 0.1 with an API key. What changes? =

The saved API key is deleted when you update, and a notice asks you to connect with Kreosus once more. Sign-in keeps working until you do, and readers stay linked.

= What happens when Kreosus cannot be reached? =

Gated content stays closed and the reader sees the teaser. Each failure is written to the PHP error log.

= How fresh is the access check? =

Kreosus answers for each reader and post. The answer is kept for 10 minutes, and dropped when the reader signs in or out, or when the post changes.

== Screenshots ==

1. Settings > Kreosus: the Status panel and the Connect with Kreosus button.
2. A support button, a badge and a creator card in a post.
3. A supporters-only post as a reader without access sees it: the teaser, the Support button and the Sign in button.
4. The post editor: choose who can read the post.

== External services ==

This plugin connects to Kreosus (https://kreosus.com), run by the Kreosus team, to show embeds, to sign people in and to check memberships. It contacts kreosus.com in these cases:

* **Settings > Kreosus, when an administrator connects the site:** the browser goes to kreosus.com/connect/site with the site's address, its sign-in and return addresses, its name and the permissions it asks for. After approval the site sends the one-time code to `/oauth/site-connect/token` and stores the client id and secret it gets.
* **When the site reads your tiers, tests or disconnects the connection:** the site gets its own token from `/oauth/token` with its client id and secret, reads `/api/v1/profile`, and deletes its registration with `/api/v1/site-clients/self`.
* **When a reader clicks "Sign in with Kreosus":** the browser goes to kreosus.com to sign in. The site then sends the one-time code, its client id and client secret to `/oauth/token`, and reads the reader's Kreosus id, name, username and picture from `/api/oauth/userinfo`, plus the email address while new accounts are created and the reader shared it.
* **When a signed-in reader opens supporters-only content:** the site sends who may read it and the publish date to `/api/v1/me/access` with the reader's token. The answer is kept for 10 minutes. At sign-in the site also reads the reader's memberships of the connected creator from `/api/v1/me/memberships` for the Users screen.
* **When post sharing is on and a post is published, changed, unpublished, trashed or deleted:** the site sends the title, a short text (the teaser of a post for supporters), the post address, the featured image and who may read it to `/api/v1/posts`, or deletes the Kreosus post. When Kreosus did not confirm a new post, the site reads its own Kreosus posts from `/api/v1/posts` to find it and not post it twice.
* **When a reader unlinks the account, or the plugin is deleted:** the site asks Kreosus to revoke its tokens (`/oauth/revoke`) and to delete the site's registration.
* **On pages with a support button, creator card or badge:** the reader's browser loads `https://kreosus.com/embed.js`, a frame from kreosus.com or a badge image from kreosus.com. Kreosus receives the reader's IP address and the page address like any other web request.

Kreosus terms of use: https://kreosus.com/terms
Kreosus privacy policy: https://kreosus.com/privacy

== Changelog ==

= 0.2.3 =
* Turkish: the settings page, the editor and the badge show in Turkish on a Turkish site.
* The badge and the creator card take a language, like the support button.
* The button, badge and card blocks keep to the content column of the theme.
* The choice of who can read a post fits the editor sidebar.

= 0.2.2 =
* Security hardening: the sign-in callback sanitizes each field it reads, and [kreosus_gate] returns its content through wp_kses.
* Kreosus admin notices show only on the Plugins screen and the Kreosus settings page.
* Translations come from translate.wordpress.org; the plugin no longer bundles them.

= 0.2.1 =
* A supporter who paused a support keeps access until the paid period ends (Kreosus status "paused").

= 0.2.0 =
* Connect with Kreosus in the browser. The plugin no longer stores an API key. An old key is deleted on update.
* Who can read now matches Kreosus posts: active supporters, all supporters, or a schedule of up to four stages. Kreosus decides, so both sides agree. Older settings ("any supporter", a tier) keep working.
* Optional post sharing to your Kreosus page.
* New accounts get the email address the supporter shares, while account creation is on.

= 0.1.0 =
* First version: settings and site connection, support button, badge and creator card, Sign in with Kreosus, supporters-only posts, blocks and shortcodes.
