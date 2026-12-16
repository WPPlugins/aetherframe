=== aetherframe ===
Contributors: xenonxyz, vinerz
Tags: embed, block, shortcode, classic editor
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

show supported provider urls as aetherframe embeds in new and existing posts. preview embeds in the block editor and the classic editor.

== Description ==

connect your aetherframe account and paste a supported provider url, such as a YouTube or Vimeo video, on its own line. by default, WordPress checks your account for an existing frame. in Settings → aetherframe, choose independently how published posts and editor previews handle urls.

when WordPress renders a public post, the plugin uses a stored embed or the configured fallback. it can queue a provider url for WP-Cron to look up after the page renders. when a reader opens an aetherframe embed, their browser connects to aef.to. an issued permalink works without account keys. editor previews only look embeds up. when the editor mode creates missing embeds, the roles you choose see a create embed button on a miss, and a daily limit caps the embeds the site creates.

existing posts normally follow the published mode. choose a separate archive mode to roll out aetherframe to new posts first. the plugin records the highest post id when these controls first run on the site, and posts up to that id form the archive. existing embed blocks, standalone urls and native [embed] shortcodes follow the selected mode on their next render. the plugin also handles [video] and [audio] shortcodes with a supported provider url in src. the post keeps its original url, shortcode and caption.

[WordPress plugin documentation](https://docs.aetherframe.io/sdks/wordpress/)

== Installation ==

1. in Plugins → Add Plugin, search for aetherframe or upload the aetherframe zip, then install and activate it.
2. open Settings → aetherframe. paste an existing aef.to permalink into test an embed and choose test embed. wait for “frame connected.”
3. save the matching public and secret keys for an api-enabled account. the help under the key fields links to the keys section of your account. saving checks the pair, and the connection panel then shows the account’s email, plan and embed creations. under native embed behavior, choose native WordPress, existing account embeds only, or creation of missing embeds for each context, then choose who can create embeds in the editor and how many new embeds the site creates per day. the embed test can use creation quota when editor creation is enabled.
4. open a post containing a native embed, or paste a provider url on its own line in either editor. if full pages are cached, purge the page cache to see the new output.

operators can define AETHERFRAME_PUBLIC_KEY and AETHERFRAME_SECRET_KEY together in wp-config.php. constants take precedence over saved settings. database administrators and backup operators can read credentials saved in the database.

== External services ==

the plugin uses two aetherframe services: the api at aetherframe.io, which reads the connected account and looks up and creates embeds, and the frame service at aef.to, which serves them.

your WordPress server sends signed account checks to https://aetherframe.io/v1/account. entering a key pair in settings sends a check before the pair is saved. while keys are saved or defined in wp-config.php, WordPress also checks the account when you choose check connection, when the settings page opens more than 15 minutes after the last check, or more than a minute after it while no answer has named the account, on a 15-minute WP-Cron schedule, and through WP-Cron after the service refuses an embed request with status 401, 402 or 403. the signed token contains the public account key, a request identifier and timestamps, and WordPress adds its version and the site address in its default user agent header. the service answers with an identifier of the account, the account’s email, plan, api access, this period’s embed creations and a revision that changes when one of the account’s permalinks changes. the identifier is a hash that names the account alike for each of its key pairs, so new keys for the same account keep the stored frames. until an answer names the account of the saved keys, the site sends no embed request. the site stores the answer in its options table and shows it to administrators in settings.

your WordPress server sends signed embed requests to https://aetherframe.io/v1/embed for provider urls. while it renders a public post, WordPress sends no api request and can queue a supported provider url that has no current stored embed, and WP-Cron looks the url up after the page renders. WordPress also sends this request from an editor preview of a supported url, for a few waiting urls when you choose check connection in settings, and when you submit a provider url to the embed test in settings, to the insert controls or to the create embed button. the signed token contains the provider url, with any character outside ascii after its host percent-encoded as browsers send it, the public account key, a request identifier, timestamps and, on a request that only looks an embed up, `existingOnly`. WordPress adds its version and the site address in its default user agent header. editor previews and existing-only mode use no creation quota. creation mode can use quota from WP-Cron after a page queues a url the account does not hold, and when a background recheck finds that the account no longer holds a stored embed. in the editors, only the create embed button, the insert controls and the embed test can use quota, depending on the editor mode, the roles allowed to create and the limits. the daily limit in settings caps these creations. the signing secret stays on your WordPress server.

when an editor or reader views an aetherframe frame, their browser loads it from aef.to, which receives the browser’s network address and, under the plugin’s frame policy, the embedding origin as its referrer. the provider may receive browser requests and cookies when its content loads. native embeds and configured fallback players can connect the browser directly to their providers. while a url waits for its first lookup, readers see the provider’s own embed or your fallback html. visitors without the local JavaScript runtime see a link, which points to the original url for a native provider url and to the issued permalink for the aetherframe block or shortcode.

[service terms](https://aetherframe.io/legal/terms) | [privacy policy](https://aetherframe.io/legal/privacy)

== Frequently Asked Questions ==

= how do you edit an embed in the classic editor? =

in the classic editor, edit the provider url on its own line or inside [embed]…[/embed] in the Text tab, then switch to the Visual tab to see the frame. use insert aetherframe to add an issued permalink. in the block editor, use the aetherframe block.

= what happens to links and unsupported providers? =

WordPress keeps ordinary hyperlinks and handles other providers as usual. for supported urls without an available frame, choose native WordPress or paste fallback html in settings. use {url} for the provider url, for example `<a href="{url}">open the original</a>`. the plugin allows basic formatting, links and sandboxed iframes. the site stores each embed the service confirms for 30 days. a stored embed becomes eligible for a background check after 12 hours, or sooner if the account’s permalink revision changes. settings shows how many embeds are stored and their size. purge stored embeds clears stored embeds and pending lookups, and the account stays connected. a url the account does not hold is remembered for 6 hours, and other failures for up to an hour. while the service cannot answer a recheck, the site keeps showing the frame it last stored.

the site keeps each stored frame, each remembered url and each request count as an option in its database, so a persistent object cache that evicts or flushes its copies loses none. a WP-Cron event scheduled every 15 minutes, with or without saved keys, deletes the frames and remembered urls whose time ran out.

= why does a new url show the provider’s own embed first? =

WordPress sends no api request while it renders a public post. when WordPress renders a url without a stored embed, it shows the provider’s own embed or your fallback html and can queue the url for WP-Cron to look up after the page renders. after a lookup stores an embed, WordPress can show it the next time it renders the post. a full queue, a lookup miss, an outage, a pause in requests or a page cache can keep the fallback in place on later views. for ten minutes after a view queues a url, the page asks page-cache plugins not to cache it, and the plugin fires the `aetherframe_frame_stored` action with the provider url and the permalink whenever it stores a frame, so a page-cache plugin can purge the pages that show the url. the lookup queue holds up to 200 urls; a view that finds it full queues nothing, and a later view can queue its url. WP-Cron processes queued lookups in the background. when the settings page reports how long the oldest url has waited for a lookup, check the WP-Cron schedule and any request pause shown there. choose check connection to process up to five queued urls manually. a system cron job can run WP-Cron on a site with little traffic.

= who can create embeds, and how many? =

editor previews never create embeds. when the editor mode creates missing embeds, the roles chosen under who can create embeds in the editor, by default authors, editors and administrators, see a create embed button on a miss and can create through the insert controls. new embeds per day, 100 by default, caps the embeds the site creates in a day across the editors and WP-Cron; 0 removes this limit, and the plan’s own limit still applies. the site reserves one place in its daily limit before requesting a new embed. it can release that place after a confirmed refusal. if the service may already have created the embed, or the counter is busy when the plugin tries to update it, the request stays in the site’s daily count. the account’s plan has its own creation limit. the plugin sends no creation request and the editors offer no create embed button until an account check for the saved keys has answered, and while that answer finds no embed creations left in the plan’s period. the embed test in settings follows the same limits and says which limit stopped a creation. in creation mode, the test can refresh the account after a lookup miss before checking whether it can create the embed.

= what happens when the keys stop working? =

the connection panel shows the error, and the plugin stops looking up and creating embeds. WordPress can still show unexpired embeds stored for the last confirmed account, for up to 30 days after their last check. confirm the keys in your account, then choose check connection, or choose disconnect account and save new keys. while the service refuses the keys, the scheduled check asks it again at most once an hour.

when aetherframe refuses an account check and the date of its answer puts this server’s clock more than two minutes ahead of aetherframe’s, or at least three minutes behind it, the connection panel reports how far ahead or behind the clock was. aetherframe refuses requests signed at that clock difference. correct the clock, which most hosts keep in sync with NTP, then choose check connection.

= what happens to stored embeds when you change keys? =

saving keys asks aetherframe which account they belong to, and stored embeds show only under keys whose answer named their account. until that answer arrives, for example while aetherframe cannot be reached, pages show the provider’s own embed or your fallback html and the plugin waits for account confirmation before sending provider urls to the embed api. a first check without an answer is tried again a minute later, then on the 15-minute WP-Cron schedule, and opening the settings page sends a check when the last one is more than a minute old. keys set in wp-config.php are asked about at the next WP-Cron run. new keys for the same account then show the stored embeds again. when the service names another account, the plugin forgets the stored embeds of the previous account and looks each url up again under the new one. disconnecting removes the saved keys, and pages show no stored embed until keys are saved again.

= why did creation succeed while the preview failed? =

allow the editor hostname in your aetherframe account and allow https://aef.to in the embedding page’s frame policy. the frame must answer the sdk handshake before the embed test reports a connection.

= what happens on deactivation or deletion? =

deactivation restores native WordPress rendering for the original urls and native shortcodes and stops the periodic account check, the background lookups and the cleanup of expired frames. explicit aetherframe blocks display their saved links. WordPress can display an inactive [aetherframe] shortcode as text. deleting the plugin removes every option it saved, from the credentials and account details to the stored frames, the lookup queue and the daily count, from every site of the installation. posts keep their content.

== Source code ==

the plugin includes readable JavaScript and the MIT-licensed browser sdk. the sdk’s TypeScript source and build information are in assets/vendor/source and assets/vendor/README.txt.

== Changelog ==

= 1.0.0 =
* shows aetherframe in native embeds of new and existing posts, with previews in the block editor and the classic editor, an aetherframe block and shortcode, and an embed test in settings.
* WordPress sends no api request while it renders a public post: WP-Cron looks up and creates embeds in the background, and a url without a stored embed shows the provider’s own embed or the fallback html.
* a connection panel shows the account, its plan and its embed creations, names a server clock that aetherframe refuses, and stops requests while aetherframe refuses the keys.
* editor previews only look embeds up. a create embed button on a miss creates the embed for the roles you allow, within a daily limit for new embeds and the plan’s creations.
* stored embeds show only under keys whose account aetherframe has confirmed, and keys for another account replace them.
* frames, remembered urls and request counts are kept in the database, so a persistent object cache that evicts or flushes them loses none.
* frames carry the provider’s title for screen readers and their link. feeds and AMP pages keep native WordPress embeds.
* the aetherframe_frame_stored action lets page-cache plugins purge the pages of a url once its frame is stored.
