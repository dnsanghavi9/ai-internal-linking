=== AI Internal Linking ===
Contributors: aiil
Tags: internal links, seo, ai, gemini, embeddings, content
Requires at least: 5.8
Tested up to: 6.5
Requires PHP: 7.4
Stable tag: 2.16.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Retrieval-based internal linking. Embeds every post at the passage level, matches posts by semantic similarity, and grounds each link anchor in a real source sentence. Works on any niche — no topic lists, no per-niche configuration.

== Description ==

AI Internal Linking indexes each post once by splitting it into passages and embedding them (Gemini embeddings). Posts are matched by document-level embedding similarity, and each link is grounded: the plugin retrieves the source passage most relevant to the target and takes the anchor verbatim from that passage. Because matching and anchoring are both semantic, the plugin generalises across niches without any hardcoded vocabulary.

The generative AI model is optional and used only as a fallback to pick an anchor when a passage has no clean one.

Features:

* Passage-level embedding index per post (re-runs on edit; unchanged content is skipped)
* Semantic, domain-general matching by embedding cosine similarity (top-K neighbours per post)
* Grounded anchors: retrieved from the most relevant source passage, so links never fail to insert
* Precision gate: a link is only prepared when the source has a passage relevant enough to host it
* Both-direction candidates for strongly related pairs, with reciprocal-link avoidance
* Approve / reject / edit suggestions, or auto-insert above a confidence threshold
* Orphan page detection with one-click inbound-opportunity generation
* Daily link health checks for broken or trashed targets
* Browser-driven batch processing (no reliance on WP-Cron) plus WP-Cron background processing
* JSON export of every dataset for auditing

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`.
2. Activate through the *Plugins* screen.
3. Go to **AI Linking → Settings** and add your Gemini API key.
4. Click **Index Existing Posts** on the dashboard to run the initial scan.
5. Open **Link Opportunities** and use **Prepare all pending anchors**, then review.

== REST API ==

Manage a site from outside WordPress — useful for running a fleet from one dashboard instead of
logging into each wp-admin.

**Authentication.** Every route requires an administrator (`manage_options`). Use a WordPress
Application Password (Users -> Profile -> Application Passwords) as HTTP Basic auth, over HTTPS:

    curl -u "admin:xxxx xxxx xxxx xxxx xxxx xxxx" https://site.com/wp-json/aiil/v1/health

Application Passwords are used rather than a plugin-specific token because they are per-site,
individually revocable, never reuse the account password, and are enforced by WordPress itself.

**GET /wp-json/aiil/v1/health** — the "is this site OK?" call. `ok` is true only when the index is
genuinely complete: it verifies passages really exist rather than trusting the indexed marker.
`issues` may contain no_api_key, posts_not_indexed, indexed_without_passages, failed_jobs,
rate_limited, wp_cron_disabled.

**GET /wp-json/aiil/v1/settings** — current settings. The API key is never returned; you get
`api_key_set` and `api_key_last4` instead.

**POST /wp-json/aiil/v1/settings** — partial update; only the keys you send change. Pass
`"verify": true` with an `api_key` to make one tiny embedding call and confirm the key works
BEFORE it is stored, so a fleet rollout cannot quietly install a dead key.

    curl -u "admin:APP_PASSWORD" -H "Content-Type: application/json" \
      -d '{"api_key":"AIza...","verify":true}' \
      https://site.com/wp-json/aiil/v1/settings

**POST /wp-json/aiil/v1/index** — start indexing. `mode` is `index_only` (default: embeddings for
the existing library, no link suggestions for it) or `full` (the whole pipeline). Unchanged posts
are skipped when the worker reaches them.

**POST /wp-json/aiil/v1/queue/retry-failed** — put failed jobs back in the queue with a fresh
attempt budget (the REST equivalent of the Dashboard button). A job that failed three times,
typically while the key was throttled, is otherwise abandoned permanently, and an unindexed post
can neither give nor receive links. Also clears any rate-limit pause. Returns `requeued`.

**POST /wp-json/aiil/v1/queue/run** — process one batch now (`limit`, 1-100, default 20). Lets an
external scheduler drive a site directly, which matters because WP-Cron only fires on page visits,
so a low-traffic site can otherwise sit on a full queue indefinitely. Repeat until `done` is true.

== Changelog ==

= 2.16.0 =
* Indexing now embeds SEVERAL posts per request instead of one. A typical post has ~13 passages, so embedding it alone left most of a request empty and a site made roughly one API request per post. Posts are now grouped (new "Posts Per Embedding Call" setting, default 5) and the request size raised to 100 texts, cutting embedding requests about 5x for the same number of tokens.
* This targets requests-per-minute, which is the quota a fleet sharing one API key exhausts first — typical usage shows RPM maxed out while tokens-per-minute sits around a third of its limit.
* Safe by construction: vectors are matched back to each post by offset and the count is verified before use, they are keyed by content hash so a post edited mid-run is re-embedded rather than given stale vectors, and any failure falls back to embedding each post on its own exactly as before. Set the value to 1 to restore the old behaviour.
* New "Passage Size" setting (passage_max_tokens, default 1900). Passages are the unit that gets embedded, so bigger passages mean far fewer texts and far fewer API requests: a typical 1,500-word post goes from ~20 passages to ~2, and a full 678-post index from ~143 embedding requests to ~21. Consecutive paragraphs are now packed together up to the cap instead of each paragraph becoming its own passage.
* TRADE-OFF worth understanding: the passage is also the span a link is placed in. At 1900 tokens a passage is roughly half an article, so link placement becomes coarser - the inserter can no longer match the passage to a single paragraph and falls back to best-effort placement across the post (headings are still shielded and the word-gap still honoured). Set a smaller value for more precise placement: 500 tokens still cuts requests about 3.5x while keeping passages 2-4 paragraphs long; 166 reproduces the old behaviour.
* Changing this setting changes every post's content hash, so the next index run re-embeds the whole site once.
* Passage size is converted to characters at a pessimistic 3 chars/token, and the per-text truncation was lowered from 8,000 to 6,000 characters, so a passage can never exceed gemini-embedding-001's documented 2,048-token per-text limit and be silently truncated.

* Note: Google does not document whether one batchEmbedContents call counts as a single request or as one per text against RPM. Grouping reduces HTTP round trips (and therefore indexing time) either way; whether it also reduces RPM depends on that accounting, so watch your AI Studio rate-limit page after upgrading.

= 2.15.0 =
* New REST endpoint POST /wp-json/aiil/v1/queue/retry-failed — the REST equivalent of the Dashboard's "Retry failed jobs" button, so a fleet controller can recover abandoned jobs without opening wp-admin. Returns how many were requeued and clears any rate-limit pause.

= 2.14.0 =
* New REST API (namespace aiil/v1) for managing a site from another application: GET /health, GET and POST /settings, POST /index, POST /queue/run. Built for running a fleet from one place instead of logging into each wp-admin. See the REST API section above.
* Every route requires an administrator and authenticates with a WordPress Application Password over HTTPS. No plugin-specific token is introduced: Application Passwords are per-site, individually revocable and never reuse the account password.
* The API key is write-only over REST — it is never returned by any endpoint (you get a set-flag and its last 4 characters). Writing a key accepts "verify": true, which makes one tiny embedding call to prove the key works before storing it, so a rollout across many sites cannot quietly install a dead key.
* POST /queue/run lets an external scheduler drive the queue, which matters because WP-Cron only fires on page visits.

= 2.13.0 =
* New "Index health" panel on the Dashboard answers "is indexing actually done?" with evidence rather than a status flag. It verifies passages really exist rather than trusting the indexed marker, so it catches the case where a post is marked indexed but has no passages behind it — posts in that state cannot host a link and quietly fail every suggestion as "Low relevance". Shows fully-indexed vs not-yet-indexed vs broken, plus failed jobs.
* The same figures are included in the JSON export (meta.index_health), so a whole fleet can be checked without opening each site.

= 2.12.0 =
* New Dashboard option: "Build index only (no suggestions for old posts)". Use it when you only want posts published from now on to be linked. It creates the embeddings for your existing library — which is required, because a new post can only be matched against posts that have been indexed — but generates no link suggestions for that library, so there is no review pile and no AI verification spend on old content. Cost is embeddings only, once per post. New posts then link themselves automatically via Auto-Link New Posts.

= 2.11.0 =
* New setting "Candidates Per AI Call" (Settings → AI Verification). Verification can now judge several links in one request instead of one at a time, cutting the wall-clock time of a large verification run several-fold and using far fewer requests against a rate-limited key. Default is 1, so behaviour is unchanged until you raise it.
* Batching is built so it cannot change outcomes: each batch holds at most ONE candidate per source post (so the per-source allowance is still checked before every judgement and no verdict is bought that the source cannot use), the free cap/budget guards still run per candidate before the call, verdicts are matched by explicit id rather than position, and any candidate the model omits — or a batch that fails outright — falls back to its own single call. The judging criteria are shared verbatim between the single and batched prompts.
* Suggested rollout: try 5 first and compare your kept/rejected mix and a few anchors against current results before raising it further.

= 2.10.2 =
* Completes the 2.10.1 fix. Renaming the columns was right, but the passage query then aliased them straight back ("embedding AS vector") — and VECTOR is reserved in MySQL 9 / MariaDB 11.7 even when used as an ALIAS, so the SELECT was still a syntax error and passages were still invisible to link placement. The query and its callers now use the real column names throughout.
* On affected sites the stored passages are already correct, so no re-indexing and no new embedding spend is needed — Review Links → Re-evaluate is enough to reprocess them.

= 2.10.1 =
* CRITICAL: found the real reason some sites could index every post yet never place a single link. The passages table declared a column named "vector", which became a RESERVED WORD in MySQL 9.0 and MariaDB 11.7. On those servers the CREATE TABLE silently failed, so the table never existed, every passage insert failed, and posts were recorded as indexed with no passages behind them — every link then failed the passage-relevance gate and was filed as "Low relevance". Sites on older MySQL were unaffected, which is why this only appeared on some hosts.
* The columns are renamed to passage_text and embedding, and the table is rebuilt automatically on update. Affected posts are flagged for re-indexing, since passages are derived data and regenerate from a normal re-index.
* Indexing failures now include the database's own error message, so a schema-level problem can no longer look like an AI or quota problem.

= 2.10.0 =
* Hardened indexing for large sites (500+ posts), where API rate limits are hit routinely.
* Rate limits no longer destroy work. A 429/quota/overload error is recognised as the API asking us to slow down: the job keeps its retry budget, goes straight back in the queue, and the worker pauses for two minutes. Previously three throttled attempts marked a post permanently failed, so a large site could silently lose dozens of posts — unindexed posts can neither give nor receive links.
* Embedding requests are now sent in bounded chunks (20 texts each) instead of one huge request per post. A long post could previously send 60+ texts in a single call, which is far more likely to be rejected or truncated.
* Failed jobs are recoverable: the Dashboard now warns when jobs have been given up on and offers "Retry failed jobs", which requeues them with a fresh attempt budget. Previously the only way back was clearing all plugin data.
* The Dashboard shows when processing is paused by a rate limit, and the browser runner waits it out instead of retrying every second against a throttled key.

= 2.9.1 =
* CRITICAL: a partial embedding response could silently produce posts with a document vector but NO stored passages. Because links are placed inside passages, every suggestion from such a post then failed the relevance gate and was filed as "Low relevance" — a site could index cleanly, generate thousands of opportunities, and end up unable to insert a single link, with no visible error. Most likely to hit large sites on a rate-limited or free-tier API key.
* The embedding call now fails loudly when the API returns fewer vectors than texts sent (typically a quota/rate limit), so the job retries instead of storing an unusable index.
* Indexing now writes passages first and records the number ACTUALLY stored. Previously it logged and saved the number of text chunks prepared, which hid the failure and left a passage_count that did not match reality. A post with zero stored passages is no longer marked as indexed.
* Re-indexing now self-heals a site already in this state: a recorded passage count is trusted only if the passage rows really exist, so a plain re-index repairs it — no need to clear plugin data.

= 2.9.0 =
* Anchors can now be placed even when the author split them with inline formatting. A phrase like "rental cars in Bozeman" that appears in the post as "rental cars in <strong>Bozeman</strong>" previously could not be found and the link was abandoned; it now matches, and the original formatting is preserved inside the link. Balanced-tag and nested-link guards mean a match is never wrapped in a way that would emit broken HTML.
* One-word anchors that read as filler are no longer used. Verbs and vague nouns ("helps", "prevents", "buy", "trust", "variety", "key", "list") are rejected as lone link text, while genuine one-word topics are kept — a single word now has to either be an acronym (PPF, DIY, SIP) or actually name the destination. When a lone word is filler the refiner prefers a real multi-word phrase instead.
* Fixed the stemmer so plurals match their singular ("brakes" now matches a "Brake Repair" title, previously stemmed to "brak"), which had been causing good one-word anchors to look unrelated to their target.

= 2.8.2 =
* Cost tab rate defaults updated to gemini-3.1-flash-lite pricing: Generative Standard 0.25 in / 1.5 out, Flex 0.125 in / 0.75 out (embeddings unchanged at 0.15), per 1M tokens. Existing sites still on the old placeholder rates are migrated automatically on update; a rate you have edited yourself is never overwritten. Rates are display-only, so this simply re-prices the Cost tab — recorded token usage is untouched.

= 2.8.1 =
* CRITICAL: fixed a loop that repeatedly re-billed AI verification. When auto-insert failed (e.g. the anchor could not be placed), the link was reverted to "ready" — which made it eligible for AI verification again, so a permanently unplaceable link was re-verified and re-failed on every pass, forever, spending API credit with no possible progress. Such links now land in a terminal "Insert failed" state with the reason recorded, and are never re-verified automatically. They stay fully actionable: re-prepare, or insert with your own anchor.
* Fixed the anchor selection that caused those failures. The phrase builder was blind to punctuation, so it could stitch a phrase across a sentence or paragraph boundary ("DDC Wheels. Their dually wheels", "rental cars in Bozeman, Hatch Adventures"). Because a link can only be placed inside one HTML block, those anchors could never be found in the post. Phrases now stop at sentence and clause boundaries.
* Anchor quality: a word from the target's body now has to be corpus-distinctive (IDF) as well as repeated, and the filler-word list was widened. Previously ordinary words like "they", "also" and "get" were treated as topic words, producing anchors such as "they also get health transport billing".
* Insertion now falls back to the stored anchor if a refined phrase cannot be placed, so a refinement can never lose an otherwise good link.

= 2.8.0 =
* New "Cost" tab: shows what the pipeline has actually spent on Gemini API calls, broken down by call type (Embeddings / AI Verification / AI Anchor Fallback), model, and service tier. AI Verification and AI Anchor Fallback rows use exact token counts returned by the API ("Measured"); Embedding rows are an estimate from text length, clearly labelled ("Estimated"), since the embedding API does not report token usage. Dollar cost is computed at display time from configurable $/1M-token rates in Settings, so correcting a rate re-prices the whole history instantly with no data loss. Includes a "Reset Usage Log" tool.
* Author updated to Sanghavi Devarsh.

= 2.7.0 =
* Default generative model is now gemini-3.1-flash-lite (gemini-2.5-flash-lite is being retired for new accounts); configurable in Settings. Existing installs keep their saved model.
* New Service Tier setting (default Flex) runs the background AI verification on the cheaper Flex tier. Self-healing: if the tier is unsupported the request automatically retries at standard tier and logs a notice, so verification never breaks. Field name is filterable (aiil_service_tier_field) for a fleet on a changing API. Applies to the generative model only, not embeddings.

= 2.6.3 =
* Anchor refiner now also runs during placement, so the deterministic (AI-verification-off) path produces good multi-word anchors on Ready/Over-cap candidates too — previously only inserted and AI-verified links were refined. Richer anchors also raise confidence, so more clear-cut links auto-insert.

= 2.6.2 =
* New danger-zone tool: "Remove Inserted Links" unwraps every internal link the plugin added to your posts (anchor text kept, editorial links untouched), and "Clear All Plugin Data" gains an optional "also remove inserted links" checkbox. Inserted links now carry an invisible data-aiil marker so removal is surgical; links added before this are matched by URL + anchor.

= 2.6.1 =
* Anchor refiner now also uses the target article's body vocabulary, not just its title — so a lone verb like "Document" becomes a real source phrase such as "Document the scene" when the target is about documenting a crash scene. Still grounded in the source passage; no extra API call.

= 2.6.0 =
* Better anchors: after the AI picks an anchor, a deterministic refiner (no extra API call) upgrades a lazy single word to the longest phrase that exists in the source passage and overlaps the target title — e.g. "Ceramic" → "Ceramic coatings", "detailing" → "Regular car detailing" — and replaces an off-topic word ("quietly") with the on-topic phrase ("car rental in Singapore") when it is present. Applies at verification and at insertion, so links verified earlier also benefit.

= 2.5.5 =
* Links are no longer placed next to an existing link. The inserter now keeps a minimum word gap (default 3) from any link already in the post and chooses the roomiest spot for the anchor. Configurable under Settings → Insertion → Min Words From Existing Links (0 disables).

= 2.5.4 =
* Inserted internal links can now be bold (anchor wrapped in <strong>). On by default; toggle under Settings → Insertion → Bold Anchor Text. Existing links are unaffected.

= 2.5.3 =
* Links are never inserted into headings. Headings (and figure captions) are now excluded both when choosing where to link from and when writing the link — an internal link only ever lands in body copy, never an H1–H6, caption, or nav. Re-index posts to also stop headings being chosen as a link source.

= 2.5.2 =
* New-install defaults tuned for hands-off use: Max Outgoing Links Per Post 2 (was 3), Auto Insert ON, and Auto-Insert Min Confidence 75 (aligned with the AI verify threshold so verified links actually insert). Existing installs keep their saved settings.

= 2.5.1 =
* Self-updating. The plugin can now check a release source you control and update itself through the normal WordPress update screen, including the per-plugin "Enable auto-updates" toggle. Point AIIL_GITHUB_REPO at your repo to switch it on; the source is a swappable adapter (GitHub releases or your own JSON endpoint) so hosting can change later without a rewrite.

= 2.5.0 =
* Removed the "Needs a human" step. The AI is trusted to choose the anchor, so verification is now binary: a good pair with a real in-passage anchor is Verified; anything else is simply Not linked (with the reason recorded). No manual anchoring step.
* Auto-link new posts: publishing or editing a post now finds, prepares and (if AI verification is on) verifies its links automatically in the background, in both directions — so future content is woven in without a manual run. Insertion still follows Auto Insert. The bulk initial scan stays under your control on the Dashboard. New setting: Auto-Link New Posts (on by default).
* "Insert all links" button on the Ready-to-insert tab applies the whole reviewed set in one go.
* Orphans: the Suggestions in/out numbers are now clickable — they open every suggestion for that post (any status) with the anchor, scores and the reason it was kept or dropped.

= 2.4.3 =
* Link scanner hardening: www/non-www host variants are now treated as the same site (previously a site linking to its www variant could scan as having zero internal links), and document-relative hrefs are skipped rather than guessed at, so the scan can't invent an inbound link and hide a real orphan.

= 2.4.2 =
* The AI's anchor choice is now trusted. Min Anchor Score is a safety floor (default 70), not a quality bar — links no longer land in "Needs a human" when the AI already picked a good, grounded anchor. That bucket is now reserved for pairs where the AI genuinely could not find an anchor in the passage.
* Orphans page shows how many live link suggestions each orphan already has, in both directions ("in" = links pointing at it, which is what fixes the orphan; "out" = links from it).
* Review rows show the anchor the AI actually chose plus its pair/anchor scores, instead of a stale mechanical guess.

= 2.4.1 =
* Recalibrated the AI verification threshold: the new anchor-choosing prompt shifted the model's pair-usefulness scores down, so the old cut-off of 80 was rejecting good 75–79 links. Default Min Pair Score is now 75.
* Added "Re-apply thresholds (no new AI calls)" on the Review page — re-sorts every existing AI verdict under the current Min Pair/Anchor scores instantly and for free, so you can tune the cut-offs without paying to re-verify.

= 2.4.0 =
* The AI verification step now CHOOSES the anchor instead of rubber-stamping a mechanically guessed word. Given the semantically-retrieved source passage, it selects the most specific phrase (preferring a 2–5 word noun phrase, rejecting generic single words) that genuinely refers to the target, and the link is placed on that phrase in that passage.
* The chosen anchor is grounded — it must appear verbatim in the passage — so anchors can never be hallucinated and always insert cleanly.
* When AI verification is on, a relevant pair with no clean anchor now correctly becomes "Rewrite Suggested" (previously this never fired); mechanical anchor extraction is only a hint/fallback.

= 2.3.0 =
* Real orphan detection: a new "Scan existing links" tool reads every published post's HTML, resolves the internal links actually in your content to a real source→target graph, and bases orphan status on that — not just on links this plugin created. Discovered links are exportable.
* Guided one-click Dashboard pipeline (index → match → prepare → verify) with a progress bar and step checklist, so the whole flow runs from a single button.
* Statuses grouped into plain-English buckets (Ready to insert / Needs a human / Live / Not linked / In progress); the review page, menu and layout were reorganised to match.
* Export now emits integer post IDs (were strings) so exports join/compare cleanly.

= 2.2.0 =
* Fixed link pipeline ordering. Both directions of a pair are now prepared independently; a reverse direction is blocked as "reciprocal" only once its counterpart is actually kept/verified — not merely because it was considered first.
* AI verification now backfills: it keeps reviewing a source's candidates past rejected ones until the source fills its outgoing allowance or a per-source rerank budget is reached. The per-source cap is applied to the kept set, not before review.
* Reranker is now structured: it judges pair relevance (topic/product/jurisdiction/usefulness) and anchor quality (does the anchor refer to the target in-sentence) separately. A useful pair with a weak anchor becomes "Rewrite Suggested" instead of being verified or discarded.
* New settings: rerank budget per source, min pair score, min anchor score.
* Knowledge Graph page: an interactive force-directed map of posts and their semantic connections, with auto-detected topic clusters.

= 2.1.0 =
* Titles are embedded for retrieval but never stored as anchorable passages (no links inside the H1).
* Anchor selection is now specificity-aware via corpus IDF (no word lists): single-word acronyms and rare terms are eligible, phrases extend to 6 words, and generic phrases shared across the whole site are rejected instead of becoming weak links.
* Per-source top-N outgoing cap enforced before links are marked final Ready (surplus → "Over Cap").
* Embedding mean-centering + calibrated 0–100 score mapping, so similarity thresholds regain meaning.
* Optional AI verification (rerank) over Ready links: one scoped call judges reader usefulness, jurisdiction and product fit; kept links become "Verified", poor fits "AI Rejected". Auto-insert then acts only on Verified links.

= 2.0.0 =
* Rewritten around a retrieval (RAG-style) architecture: passage-level embeddings for both matching and anchor grounding.
* Removed the previous topic/importance/lexical layer entirely — matching is now purely semantic and niche-agnostic.
* New passages table; document vectors stored per post.
* Anchors are grounded in a real source passage; AI anchor selection is now an optional fallback.

= 1.0.0 =
* Initial release.
