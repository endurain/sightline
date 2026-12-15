# Vantage — User Guide

Privacy-first multi-touch attribution for WordPress. Captures the full path your
visitors take before they convert, without storing their email address.

## Install

1. Upload the plugin zip under Plugins > Add New > Upload, or copy the `vantage`
   folder into `wp-content/plugins/`.
2. Activate **Vantage**.
3. That's it for capture. Visits and touches start recording immediately.

### Updates

New versions show up under Dashboard > Updates and on the Plugins screen like
any other plugin, and "Enable auto-updates" works. They come from Vantage's
GitHub releases, not wordpress.org.

Every release is signed. Your site installs an update only if its zip matches
a signature made with Vantage's private key, which isn't stored on GitHub. A
release that isn't signed, or a download that was changed, is refused.

To check for updates the site asks GitHub about the latest release, about every
six hours, with a generic "Vantage" user agent. It sends nothing about your
site or its data. If your host blocks requests to GitHub, no update is shown;
you can still install a new zip by hand (Plugins > Add New > Upload, "Replace
current with uploaded"). Every version stays on its release page, so you can
also go back to an earlier one that way.

## How it works (plain version)

- Every visitor gets an anonymous id stored in their own browser.
- Vantage records each "touch" — the campaign (UTMs) or ad click that brought
  them, plus the referrer and landing page.
- When someone submits a form, Vantage hashes their email into a fingerprint and
  **discards the email**. The fingerprint links their visits together without ever
  storing who they are.
- You see the whole journey, including people who never converted.

## CRM fields (optional): use the names you already have

Vantage always records attribution on its own side. If you also want it in Pardot,
HubSpot or your CRM, Vantage fills hidden form fields and iframe form URLs with
the names your forms already use. You don't rename anything. It fills a field
only when it is empty and adds a URL parameter only when it isn't there yet, so it
never overwrites a value.

A field or parameter gets a value when its name is one of these:

1. **Your own names**, set in **Vantage > Settings > Form fields**. Pick a value
   (for example "First touch source") and type the names your forms use for it
   (for example `Original_Source`). Several names per value are fine,
   comma-separated.
2. **The standard names**, with no setup (you can switch them off there):

   | Name | Holds |
   |---|---|
   | `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content` | **Last touch** |
   | `gclid`, `fbclid`, `msclkid` and other click ids | The latest one seen |

   Last touch is what these names mean in GA4, HubSpot and most UTM scripts, so a
   `utm_source` field you already have keeps its meaning: it gets the campaign
   that brought the person in when they converted, even if they browsed to
   another page first (where a plain URL script would find nothing). For the
   first touch as well, add your own name for it.
3. **Vantage's own names**, if you'd rather create new fields:

   | Name | Holds |
   |---|---|
   | `vt_first_utm_source`, `vt_first_utm_medium`, `vt_first_utm_campaign` | First touch |
   | `vt_last_utm_source`, `vt_last_utm_medium`, `vt_last_utm_campaign` | Last touch |
   | `vt_first_utm_term`, `vt_first_utm_content`, `vt_last_utm_term`, `vt_last_utm_content`, `vt_first_landing`, `vt_last_referrer`, `vt_touch_count` | Fuller detail (optional) |

Names are matched exactly (see the table under "Native WordPress forms" for where
each form plugin keeps a field's name), so `utm_source` never fills a field called
`original_utm_source`.

You never add Vantage's tracking field to your WordPress forms by hand: it is
injected automatically.

**Supported form plugins** (conversions are recorded with no setup): Contact Form 7,
WPForms, Formidable Forms, Fluent Forms and Ninja Forms. Gravity Forms and Elementor
Pro forms are supported in code but not yet tested. Only submissions the form plugin
accepts are counted.

## Forms with embedded (iframe) CRM forms

If your form is an embedded Pardot/HubSpot iframe, open the **Vantage** admin
page and turn on **Enable iframe form attribution**. Then:

- Check the **form domain allowlist**. It starts with `go.pardot.com`,
  `pi.pardot.com`, `share.hsforms.com` and `share-eu1.hsforms.com`. Add your Pardot
  custom tracker domain (e.g. `go.yourcompany.com`). Subdomains match too. Only
  iframes on these domains are ever changed; YouTube, maps etc. are left alone.
- Vantage adds to the iframe's URL: `utm_source`, `utm_medium`, `utm_campaign`
  (last touch), its own first and last touch source / medium / campaign, and every
  name you added under **Form fields**. A parameter already in the URL is left as
  it is. Iframe URLs have length limits, so add only the names the form reads.
- The form has to be set to read them: in Pardot, the hidden fields must be set to
  **prefill from the URL / query string**; HubSpot prefills hidden fields whose
  internal name matches. Otherwise the values arrive in the URL and are silently
  ignored.
- Test: open a page with the form using `?utm_source=test`, inspect the iframe in
  your browser's devtools, and confirm its URL contains `utm_source=test`.

Visitors without JavaScript, or with an ad blocker that blocks Vantage, still see
the form; it just loads without attribution.

## Native WordPress forms (CRM pass-through)

To pass attribution through a native form (e.g. a form posting to Pardot or
HubSpot), the form needs a hidden field per value, named with one of the names
above (your own, a standard one, or a `vt_` one). Where each form plugin keeps the
name:

| Form plugin | Where the name goes |
|---|---|
| Contact Form 7 | the field name: `[hidden utm_source]` |
| Fluent Forms | the hidden field's **Name Attribute** |
| Formidable | the hidden field's **Field Key** |
| Ninja Forms | the hidden field's **Field Key** |
| Elementor Pro | the hidden field's **ID** (Advanced tab) |
| Gravity Forms | the hidden field's **Custom CSS Class** (Appearance tab) |
| WPForms (Pro) | the hidden field's **CSS Classes** (Advanced tab) |
| Plain HTML | `name="utm_source"` |

Elementor Pro, Gravity Forms and WPForms Pro hidden fields are not yet tested on the
real plugins (they are paid); the same mechanism is tested on matching markup.

Vantage fills them automatically, including in forms that appear later (popups). It
never overwrites a field that already has a value. Values are cleaned first (no HTML,
max 255 characters) because anyone can put anything in a link.

## The dashboard

Open **Vantage > Dashboard** in wp-admin.

- **Filters** (top row) apply to everything below: date range, campaign, channel,
  and whether channels are grouped by source or by source + campaign.
- **Tiles:** visitors, **all visits** (every entry to the site, with and without
  consent, and the share who consented; **By channel** opens the breakdown),
  conversions, conversion rate, **touches per conversion** (how many touches it
  really takes; single-touch tools can't show this), days to convert, and the top
  converting path. Conversions credited without consent have one touch by design,
  so touches per conversion, days to convert, the top paths and the top first
  touch leave them out; the tiles say so when there are any.
- **Conversion paths:** the Sankey shows each conversion's touches in order, left
  to right. Hover a node or flow for exact numbers; **Table** shows the same data
  as a table. **+ Non-converters** adds the visitors who didn't convert. Below it:
  how much credit each channel gets under four attribution models, and the most
  common exact paths.
- **Top converting pages:** the pages your forms are sent from, ranked by
  conversions, with each page's share, the people and forms behind it, and the
  channel most often seen last before someone converted there. Query strings are
  ignored, so `/contact?ref=x` counts as `/contact`. A form embedded on another
  site shows that site's name; a conversion whose page wasn't recorded is listed
  as "(page not recorded)". The top 10 show first; **Show all** lists up to 100.
- **Traffic & drop-off:** every visitor, not just converters. Where traffic
  enters, how visitors split into converted / still active / went quiet by number
  of touches, and the last channel people saw before they went quiet.

Vantage only sees what happens on your site, so "went quiet" means "stopped
visiting", not "went to a competitor".

Settings (iframe attribution, demo data) are under **Vantage > Settings**.

## Accuracy and known limits

Attribution is only useful if you know where it can be wrong. What Vantage
handles, and what it can't:

- **Caching plugins and CDNs:** supported. Capture doesn't depend on the page
  being freshly generated. If your optimizer has a "delay JavaScript until user
  interaction" setting, Vantage's script is tagged to be left out of it; if
  visitors who leave quickly seem to be missing, add `capture.js` to that
  setting's exclusions by hand.
- **Google Ads without UTMs:** auto-tagged clicks (`gclid`) count as
  `google / cpc`; Microsoft Ads (`msclkid`) as `bing / cpc`. Facebook adds
  `fbclid` to organic and paid clicks alike, so those show as `facebook / social`:
  tag your Meta ads with UTMs to see them as paid.
- **AI chats** (ChatGPT, Perplexity, Claude, Gemini, Copilot, DeepSeek and
  others) show as medium `ai`, for example `chatgpt / ai`, whether the click
  arrives with ChatGPT's `utm_source=chatgpt.com` or just a referrer. Clicks from
  the AI desktop and phone apps often arrive with no referrer and count as
  (direct); Bing's built-in chat can't be told apart from Bing search. If you tag
  a link yourself with a `utm_medium` (an AI ad, say), your medium is kept. AI
  bots that only read your pages never run Vantage's script and aren't counted.
- **(direct) traffic** includes visits whose source the browser hid: links from
  some apps and email clients, and visits from an HTTPS page to an HTTP site.
  Tag the links you control (emails, social posts) with UTMs.
- **Checkout and sign-in pages** (PayPal, Stripe, Google/Apple/Microsoft sign-in)
  aren't counted as new sources when a visitor comes back from them. A developer
  can add more (booking or checkout tools) with the `vantage_ignore_referrers`
  filter.
- **Bots and link previews** aren't counted: Slack, iMessage, WhatsApp and
  Facebook previews never run Vantage's script, and known crawlers (a maintained
  list of about 1,500), SEO tools and automated browsers are filtered. A bot built
  to look exactly like a person can still get through.
- **Your own team** isn't counted: anyone logged in who can edit posts is left
  out, and so is that browser afterwards, even when logged out. For a phone or
  browser that never logs in, open any page of your site once with
  `?vantage_optout=1` added to the address (`?vantage_optout=0` undoes it).
  Customers with accounts (subscribers, shop customers) are still counted.
- **Safari** limits cookies created by scripts to 7 days; Vantage's visitor id is
  set by your own server, so the same visitor keeps the same id for up to a year.
- **One browser, not one person:** a visitor is tied to one browser until they
  submit a form; journeys on two devices merge when the same email is used on
  both.
- **Timezone:** every date range is whole days in your site's timezone, shown at
  the top of the dashboard. Set it (Settings > General) to the same timezone as
  your GA4 property and CRM so daily numbers line up.
- **Consent:** where your banner asks for consent, journeys, paths and visitor
  numbers cover only visitors who agreed. "All visits" on the Traffic tab counts
  everyone, with and without consent (see Privacy).
- **Fake data:** Vantage only accepts touches that come from your own site's pages,
  in a sane shape and volume. Like every client-side analytics tool, it can't
  fully stop someone who deliberately scripts fake visits.

## Ask an AI assistant

Vantage can answer questions from an AI assistant (Claude, ChatGPT, Cursor, or an
automation tool), so you can ask "which campaigns brought leads last month?" without
opening wp-admin. If the same assistant is connected to your ad accounts, it can
combine both, for example into cost per lead.

1. Go to **Vantage > Settings > AI assistant access** and create a key, one per
   person or tool. Copy it: it's shown only once.
2. Add a connector (an "MCP server") in your assistant using the **endpoint** shown
   there, with the header `Authorization: Bearer <your key>`. For example, in
   Claude Code:

       claude mcp add --transport http vantage https://yoursite.com/wp-json/vantage/v1/mcp \
         --header "Authorization: Bearer vtk_..."

3. Ask away. The assistant can read summaries, credit per channel, conversion paths,
   traffic and drop-off, and the top converting pages, for any date range, campaign
   or channel.

By default a key gets summaries only: totals and counts, nothing about one visitor.
**Per-conversion paths** are off unless you allow them for the key (tick the box when
creating it, or **Allow** in the key list). With them, the assistant can also list
each conversion with the channels that led to it, the times, the form and the page,
which is what it needs for questions like "what did last week's demo requests have
in common?". Those rows have no name, email or id, but someone with your CRM could
match one to a lead by its time, so they are personal data, and they go to the
assistant's provider. Allow them only for assistants you'd trust with that, and say
so in your privacy policy if you do.

What it never sees: emails, names, form contents, IP addresses or internal ids. It
can't change anything. Every request is listed under **Recent assistant requests**, and revoking
a key cuts that assistant off immediately. Your site must use HTTPS. Each key can
make 60 requests a minute (a batch of several requests counts each one, and holds
at most 10), so a busy or runaway assistant can't slow your site down.

Chat apps that add connectors by signing in through a web page (rather than with a
key) aren't supported yet.

## Privacy

- Email addresses are never stored. Only a one-way fingerprint is kept.
- Links often carry personal data (`?email=...`, email-platform subscriber tokens,
  order keys). Vantage removes those from page addresses and campaign values before
  storing them: known personal or secret parameters are dropped, any email becomes
  `[email]`, and for the site a visitor came from only the address of the page is
  kept, not its query. Names or phone numbers typed into free text can't be
  detected; a developer can add site-specific parameters with the
  `vantage_pii_params` filter.
- Marketed accurately: this is privacy-first and pseudonymous, not "anonymous."

The settings below are under **Vantage > Settings > Privacy**.

### Consent

Where the law requires consent before tracking (EU, UK and others), Vantage
waits for it. Until the visitor agrees, nothing is stored in their browser and
they get no visitor id, so their visits aren't linked into a journey. What
Vantage still does for them is under "Visitors without consent" below.

- **Follow the consent banner if there is one** (default). Most consent banners
  (Complianz, CookieYes and others) report the visitor's choice through the free
  **WP Consent API** plugin. Install it next to your banner and Vantage follows
  the banner. Without it, Vantage captures every visitor as before.
- **Always wait for consent.** No visitor is tracked until a consent signal arrives.
  Use this when your banner doesn't support the WP Consent API, and have the
  banner run `window.vantageConsent = true` when the visitor agrees (on every
  page), or send
  `document.dispatchEvent(new CustomEvent('vantage:consent', { detail: { granted: true } }))`.
- **Ignore consent signals.** For sites that have decided no consent is needed.
- **Category:** Vantage waits for the "Statistics" category by default. Pick
  "Marketing" if your banner or your lawyer puts attribution there.

If a visitor withdraws consent, Vantage stops and deletes what it stored in their
browser. Data already sent to your site stays until retention or an erasure
request removes it. If the visitor agrees only after clicking to another page, the
campaign on the page they landed on is not part of their journey (it is still in
the visit counts).

Note: most banners can ask for consent only where the law requires it (opt-in in
the EU and UK, opt-out elsewhere). Vantage follows that: visitors in opt-out
regions are tracked unless they decline.

### Visitors without consent

People who decline or ignore the banner can still be counted, without anything
stored in their browser and without an id:

- **Count their visits, and credit a form sent from the page they landed on**
  (default).
  - *Visits:* when someone enters your site (a campaign link, a link from another
    site, or a direct visit), Vantage counts one visit for that source. It keeps a
    number per hour and source, and nothing about the visitor: no id, no IP
    address, no page address. Clicks between your pages, reloads and the back
    button aren't counted. The dashboard shows the total in the **All visits**
    tile and by channel on **Traffic & drop-off > All visits, with and without
    consent**, with the share who consented.
  - *Forms:* on the page the visitor landed on, Vantage puts that page's campaign
    in a hidden field of each form (and in your CRM fields). If they submit a form
    there, the submission is credited to that campaign, as a one-touch journey.
    If they click to another page first, the campaign is gone (nothing may be
    stored to carry it) and the submission isn't recorded. This covers the most
    common paid case: an ad click to a landing page with a form.
- **Count their visits only.** No form credit.
- **Nothing.** Visitors without consent are invisible to Vantage.

What the trade-offs mean:
- Visitors without consent never get multi-touch journeys, only the one touch.
  The dashboard's conversions tile says how many conversions came that way, and
  the journey stats (touches per conversion, days to convert, top paths) leave
  them out so they don't pull the averages toward one touch and zero days.
- Crediting a form links a campaign to the person's (hashed) email without their
  consent. That relies on "legitimate interest" for knowing where your own leads
  came from; say so in your privacy policy, or pick "Count their visits only".
  Ask your own lawyer; this guide isn't legal advice.
- The visit count is of entries, not people: one person visiting twice counts
  twice. Like any analytics counter, it can be inflated by someone scripting fake
  visits.
- Iframe forms (Pardot, HubSpot embeds) get the campaign of the page the visitor
  landed on in their URL, like other forms, and only there. The submission goes
  to your CRM with that campaign; Vantage itself doesn't see iframe submissions,
  so they aren't in its conversion counts.
- To count the visit with the right consent answer, Vantage sends it when the
  visitor agrees, leaves the page, or after 30 seconds. A visit from a browser
  that is closed abruptly (some phones) can be missed.

### Keep data for

Pick how long visits, visit counts and form submissions are kept: everything (default), 3 or 6
months, 13 months, 2 or 3 years. Older data is deleted once a day. If a
submission is kept but some of the visits before it are older than the limit,
its path starts at the limit.

### Requests from a person (deletion and export)

Use WordPress's own tools: **Tools > Erase Personal Data** and **Tools > Export
Personal Data**, with the person's email. Vantage hashes the email the same way it
does for form submissions and deletes (or lists) the matching records on every
device the person submitted a form from. Visits on a device they never submitted a
form on can't be linked to their email and aren't found.

### Pepper (the secret in the email hash)

The pepper is mixed into every email before hashing, so stored hashes can't be
matched against a list of known emails. By default it's stored in the database,
next to the hashes. If your host lets you edit `wp-config.php`, move it there:

1. In the Pepper section, open **Show the line** and copy it into `wp-config.php`
   exactly as shown. A different value breaks matching for everyone already
   recorded.
2. Reload the page and click **Remove the database copy**.

Vantage warns you if `wp-config.php` and the database disagree, or if the pepper
was changed and the original is gone. Keep the line if you ever move the site.

### Deleting the plugin

Deleting Vantage (Plugins > Installed Plugins > Delete) removes all of its data:
its tables, settings, API keys and the pepper. Tick **Keep Vantage's data** first
if you plan to reinstall. Deactivating never deletes data. A `VANTAGE_PEPPER` line
in `wp-config.php` is yours to remove.
