=== Hoolaha ===
Contributors: hoolaha
Tags: social media, content, scheduling
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 0.1.0
License: MIT
License URI: https://opensource.org/license/mit

Import AI-written articles from Hoolaha and share your published posts to social channels.

== Description ==

Hoolaha connects your site to your free account at hoolaha.net. The plugin does two things and nothing else:

* **Import articles.** Pick articles written by the Hoolaha article factory and import them as posts, with the cover image as the featured image. Imports are drafts by default.
* **Share posts.** When you publish a post, the plugin can share it to the social channels you connected in Hoolaha.

You set up your brand, topics and channels in Hoolaha. This plugin never configures them. Add your API key under Settings > Hoolaha to start.

== Installation ==

1. Upload the plugin and activate it.
2. Create a free account at hoolaha.net and create an API key.
3. Open Settings > Hoolaha, paste the key and your brand ID, and save.

== External services ==

This plugin connects to the Hoolaha service at https://hoolaha.net (API under https://hoolaha.net/api). It makes no request until you save an API key.

**What is sent and when**

* Every request carries your API key in an Authorization header. The key is never sent to any other host.
* When you open Settings > Hoolaha, save the key, or press "Check again": a request to check that the key works. No site content is sent.
* If you turn on automatic import (off by default): every hour in the background, a request for the article list of your brand ID and for each new article, until you turn it off or disconnect.
* When you open Posts > Hoolaha articles: a request for the article list of your brand ID and for your remaining quota. When you press Import: a request for that one article. Cover images are then downloaded from the address Hoolaha gives for the article: hoolaha.net for a generated cover, or Pexels (images.pexels.com) for a stock cover. Your server sends only the image request to Pexels, with no key and no post content.
* When you publish a post and sharing is on: the post title, excerpt (or the caption you wrote) and its public link are sent so Hoolaha can publish it to the channels you picked. The post editor and the settings page also ask Hoolaha for your list of connected channels.
* Like every WordPress HTTP request, each of these requests carries WordPress's standard User-Agent, which includes your site address, and your server's IP address is visible to the receiving host.
* No visitor data is collected or sent. Nothing is sent for drafts, private or password-protected posts.

The service is provided by Hoolaha. Terms of service: https://hoolaha.net/terms . Privacy policy: https://hoolaha.net/privacy .

Stock cover images are served by Pexels. Terms of service: https://www.pexels.com/terms-of-service/ . Privacy policy: https://www.pexels.com/privacy-policy/ .

== Frequently Asked Questions ==

= Do I need a Hoolaha account? =

Yes. A free account at hoolaha.net gives you an API key. The plugin does nothing without one.

= Where do I find my brand ID? =

In Hoolaha, open the Brands page and open your brand. The brand ID is the long code in the address bar after /brands/. You will be asked to log in again, because the link opens in a new tab.

= Will it publish imported articles right away? =

No. Imported articles are drafts unless you change that under Settings > Hoolaha.

= Will a post be shared again when I update it? =

No. A post is shared once, on first publish. You can retry a failed share from the post editor.

= How do I send a bug report to support? =

Open Tools > Hoolaha activity. The "Hoolaha health" panel explains in plain words what is wrong and what to do. If support asks for details, open "Bug report", copy the text and paste it into your message. The report is only text on that page: the plugin never sends it, or the log, anywhere. It holds no API key, email addresses or site address.

= What happens when I delete the plugin? =

Its settings, API key and plugin data on posts are deleted. Imported posts stay.

== Changelog ==

= 0.1.0 =
* Initial scaffold.
