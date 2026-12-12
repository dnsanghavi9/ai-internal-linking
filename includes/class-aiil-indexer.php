<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns a post into passages + embeddings. This is the whole "understanding" step in V2 —
 * there is no topic extraction. A post is represented by its passage vectors (for placement)
 * and their mean (the document vector, for matching).
 */
class AIIL_Indexer {

	const MAX_PASSAGES = 60;

	public static function provider() {
		return new AIIL_Gemini_Provider();
	}

	/**
	 * Split post content into passages (paragraph/sentence sized chunks of plain text).
	 *
	 * @return string[]
	 */
	public static function split_passages( $content ) {
		// Drop headings and captions before extracting passages, so a link is never anchored to
		// heading text (the inserter also refuses to write into headings, but keeping them out of
		// the passage set means they can't even be chosen as the place to link from).
		$content = preg_replace( '/<h[1-6]\b[^>]*>.*?<\/h[1-6]>|<figcaption\b[^>]*>.*?<\/figcaption>/is', "\n\n", (string) $content );

		$text = wp_strip_all_tags( (string) $content );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = trim( preg_replace( '/[ \t]+/u', ' ', $text ) );
		if ( '' === $text ) {
			return array();
		}

		$max_chars = self::passage_max_chars();

		// Pack paragraphs into passages up to the size cap, breaking any single paragraph that
		// exceeds it at sentence boundaries. Bigger passages mean fewer texts to embed and so
		// fewer API requests; smaller ones give more precise link placement, because the chosen
		// passage is the exact span a link is anchored in.
		$paragraphs = preg_split( '/\n\s*\n/u', $text );
		$chunks     = array();
		foreach ( $paragraphs as $p ) {
			$p = trim( preg_replace( '/\s+/u', ' ', $p ) );
			if ( mb_strlen( $p ) < 25 ) {
				continue; // skip tiny fragments (headings, captions)
			}
			if ( mb_strlen( $p ) <= $max_chars ) {
				$chunks[] = $p;
				continue;
			}
			$sentences = preg_split( '/(?<=[.!?])\s+/u', $p );
			$buffer    = '';
			foreach ( $sentences as $s ) {
				if ( mb_strlen( $buffer ) + mb_strlen( $s ) > $max_chars && '' !== $buffer ) {
					$chunks[] = trim( $buffer );
					$buffer   = '';
				}
				$buffer .= ' ' . $s;
			}
			if ( '' !== trim( $buffer ) ) {
				$chunks[] = trim( $buffer );
			}
		}

		// Merge consecutive paragraphs that fit together. Paragraph boundaries are kept inside
		// the passage so the text still reads naturally to the model and to anchor selection.
		$passages = array();
		$buffer   = '';
		foreach ( $chunks as $chunk ) {
			if ( '' !== $buffer && mb_strlen( $buffer ) + mb_strlen( $chunk ) + 2 > $max_chars ) {
				$passages[] = $buffer;
				$buffer     = '';
			}
			$buffer .= ( '' === $buffer ? '' : "\n\n" ) . $chunk;
		}
		if ( '' !== trim( $buffer ) ) {
			$passages[] = trim( $buffer );
		}

		return array_slice( array_values( array_filter( $passages ) ), 0, self::MAX_PASSAGES );
	}

	/**
	 * Maximum characters per passage, from the passage_max_tokens setting.
	 *
	 * Converted at a deliberately pessimistic 3 characters per token. gemini-embedding-001
	 * documents a hard limit of 2,048 tokens PER TEXT, and prose runs 3-4 chars/token depending
	 * on density — using 3 means even the densest text stays under the limit, so a passage is
	 * never silently truncated by the API.
	 */
	public static function passage_max_chars() {
		$tokens = (int) AIIL_Settings::get( 'passage_max_tokens', 1900 );
		$tokens = max( 100, min( 2000, $tokens ) );
		return $tokens * 3;
	}

	/**
	 * Index (embed) a post. Skips work when the content is unchanged.
	 *
	 * @return array|null { passage_count, dims } or null if not indexable.
	 * @throws Exception on API/transport error.
	 */
	public static function index_post( $post_id ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || 'post' !== $post->post_type ) {
			self::delete( $post_id );
			return null;
		}

		// Body passages are the only anchorable units. The title is embedded too (it is a
		// strong topical signal for retrieval) but is NEVER stored as a passage, so a link can
		// never be placed inside the post title / H1.
		$passages = self::split_passages( $post->post_content );
		if ( empty( $passages ) ) {
			return null;
		}

		$title = trim( wp_strip_all_tags( (string) $post->post_title ) );

		$content_hash = md5( $title . '|' . implode( '|', $passages ) );
		$existing     = self::meta( $post_id );
		if ( $existing && (string) $existing->content_hash === $content_hash && (int) $existing->passage_count > 0 ) {
			// Trust the recorded count only if the passage rows are really there. A post indexed
			// by an older build could carry a count with no rows behind it; re-indexing would
			// then skip it forever and it could never produce a usable link. Verifying here means
			// a plain re-index repairs such a site — no need to clear plugin data.
			if ( self::is_up_to_date( $post_id, $content_hash ) ) {
				return array( 'passage_count' => (int) $existing->passage_count, 'skipped' => true );
			}
			AIIL_Logger::warning(
				'Stored passage count had no passages behind it — re-indexing',
				array( 'post_id' => $post_id, 'recorded' => (int) $existing->passage_count )
			);
		}

		// Embed the title first, then the body passages. If this post was embedded as part of a
		// group earlier in the tick, reuse those vectors instead of paying for a second request.
		$embed_input = array_merge( array( $title ), $passages );
		$vectors     = self::take_primed( $post_id, $content_hash );
		if ( null === $vectors ) {
			$vectors = self::provider()->embed_batch( $embed_input );
		}
		$doc_vector  = AIIL_Vector::mean( $vectors ); // includes the title vector
		if ( null === $doc_vector ) {
			throw new Exception( 'No embeddings returned for post ' . $post_id );
		}

		// Drop the title vector so $vectors aligns 1:1 with the body $passages below.
		array_shift( $vectors );

		global $wpdb;
		$now      = current_time( 'mysql' );
		$blog_id  = get_current_blog_id();
		$max_out  = (int) AIIL_Settings::get( 'max_outgoing_links', 3 );

		// Write the passages FIRST, then record how many actually landed. Doing it the other way
		// round let a post be marked indexed with a passage_count that never matched reality —
		// the post then looked healthy while every link it produced failed the passage gate.
		$wpdb->delete( AIIL_DB::passages_table(), array( 'post_id' => $post_id, 'blog_id' => $blog_id ) );
		$stored = 0;
		foreach ( $passages as $i => $text ) {
			if ( empty( $vectors[ $i ] ) ) {
				continue;
			}
			$ok = $wpdb->insert(
				AIIL_DB::passages_table(),
				array(
					'post_id' => $post_id,
					'blog_id' => $blog_id,
					'idx'     => (int) $i,
					'passage_text' => $text,
					'embedding'    => wp_json_encode( $vectors[ $i ] ),
				)
			);
			if ( $ok ) {
				$stored++;
			}
		}

		// A post with no stored passages can never host a link, so refuse to record it as indexed.
		// Throwing keeps the job in the queue to retry instead of leaving a post that looks fine
		// but silently poisons every opportunity it takes part in.
		if ( $stored < 1 ) {
			// Surface the database's own reason — without it this looks like an AI problem when it
			// is usually schema-level (a missing table, or a column the server rejects).
			$db_error = ! empty( $wpdb->last_error ) ? ' DB said: ' . $wpdb->last_error : '';
			throw new Exception( 'No passages could be stored for post ' . $post_id . ' — not marking it indexed.' . $db_error );
		}

		// Upsert the post row, preserving link counters on update.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO " . AIIL_DB::posts_table() . "
					(post_id, blog_id, doc_vector, content_hash, passage_count, max_outgoing_links, indexed_at, updated_at)
				 VALUES (%d, %d, %s, %s, %d, %d, %s, %s)
				 ON DUPLICATE KEY UPDATE
					doc_vector = VALUES(doc_vector),
					content_hash = VALUES(content_hash),
					passage_count = VALUES(passage_count),
					indexed_at = VALUES(indexed_at),
					updated_at = VALUES(updated_at)",
				$post_id,
				$blog_id,
				wp_json_encode( $doc_vector ),
				$content_hash,
				$stored,
				$max_out,
				$now,
				$now
			)
		);

		AIIL_Logger::info( 'Indexed post', array( 'post_id' => $post_id, 'passages_stored' => $stored, 'chunks' => count( $passages ) ) );
		return array( 'passage_count' => $stored );
	}

	/**
	 * Is the index actually complete and usable?
	 *
	 * Counting rows marked "indexed" is not enough — a post can carry an indexed_at timestamp
	 * while having no passage rows behind it, and such a post silently poisons every link it
	 * takes part in (it can never host one). This verifies passages really exist, so the answer
	 * to "did indexing work?" is evidence rather than a status flag.
	 *
	 * @return array{published:int,ready:int,missing:int,no_passages:int,passages:int,failed_jobs:int}
	 */
	public static function health() {
		global $wpdb;
		$blog_id  = get_current_blog_id();
		$posts    = AIIL_DB::posts_table();
		$passages = AIIL_DB::passages_table();

		$published = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'post'"
		);

		// Indexed AND provably has passages.
		$ready = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$posts} m
				 INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_status = 'publish' AND p.post_type = 'post'
				 WHERE m.blog_id = %d AND m.indexed_at IS NOT NULL
				   AND EXISTS ( SELECT 1 FROM {$passages} s WHERE s.post_id = m.post_id AND s.blog_id = m.blog_id )",
				$blog_id
			)
		);

		// Marked indexed but with nothing to link from — the failure mode worth surfacing.
		$no_passages = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$posts} m
				 INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_status = 'publish' AND p.post_type = 'post'
				 WHERE m.blog_id = %d AND m.indexed_at IS NOT NULL
				   AND NOT EXISTS ( SELECT 1 FROM {$passages} s WHERE s.post_id = m.post_id AND s.blog_id = m.blog_id )",
				$blog_id
			)
		);

		$total_passages = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$passages} WHERE blog_id = %d", $blog_id )
		);

		$failed = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM " . AIIL_DB::queue_table() . " WHERE status = %s", AIIL_Queue::STATUS_FAILED )
		);

		return array(
			'published'   => $published,
			'ready'       => $ready,
			'missing'     => max( 0, $published - $ready - $no_passages ),
			'no_passages' => $no_passages,
			'passages'    => $total_passages,
			'failed_jobs' => $failed,
		);
	}

	/**
	 * Vectors computed ahead of time by prime_embeddings(), keyed by post id.
	 * Request-scoped only — never persisted, so it cannot go stale between runs.
	 *
	 * @var array<int,array{hash:string,vectors:array}>
	 */
	protected static $primed = array();

	public static function has_primed( $post_id ) {
		return isset( self::$primed[ (int) $post_id ] );
	}

	/**
	 * Embed SEVERAL posts in one set of requests.
	 *
	 * Indexing a post on its own sends title + passages as a request that is usually only part
	 * full (a typical post has ~13 passages against a 100-text request), so a site makes roughly
	 * one HTTP request per post. Filling each request from several posts cuts the request count
	 * several-fold, which matters because request-per-minute — not tokens — is what a fleet
	 * sharing one API key runs out of first.
	 *
	 * Never throws: if anything goes wrong the cache is simply left empty and each post falls
	 * back to embedding itself, exactly as before.
	 */
	public static function prime_embeddings( array $post_ids ) {
		$inputs = array();   // post_id => array( 'hash' => string, 'texts' => string[] )
		$flat   = array();
		$map    = array();   // post_id => array( offset, count )

		foreach ( array_unique( array_map( 'intval', $post_ids ) ) as $pid ) {
			if ( isset( self::$primed[ $pid ] ) ) {
				continue;
			}
			$prepared = self::prepare_embed_input( $pid );
			if ( null === $prepared ) {
				continue; // not indexable, or already up to date — don't pay to embed it
			}
			$map[ $pid ]    = array( count( $flat ), count( $prepared['texts'] ) );
			$inputs[ $pid ] = $prepared;
			foreach ( $prepared['texts'] as $t ) {
				$flat[] = $t;
			}
		}

		if ( count( $inputs ) < 2 ) {
			return 0; // nothing to gain from grouping a single post
		}

		try {
			$vectors = self::provider()->embed_batch( $flat );
		} catch ( Exception $e ) {
			// Fall back silently: each post will embed itself and surface its own error.
			AIIL_Logger::warning( 'Grouped embedding failed; falling back to per-post', array( 'posts' => count( $inputs ), 'error' => $e->getMessage() ) );
			return 0;
		}

		// embed_batch() guarantees one vector per input, but verify before trusting the offsets —
		// a misaligned slice would attach another post's vectors to this one.
		if ( count( $vectors ) !== count( $flat ) ) {
			AIIL_Logger::warning( 'Grouped embedding returned a different count; ignoring', array( 'sent' => count( $flat ), 'got' => count( $vectors ) ) );
			return 0;
		}

		foreach ( $map as $pid => $slice ) {
			self::$primed[ $pid ] = array(
				'hash'    => $inputs[ $pid ]['hash'],
				'vectors' => array_slice( $vectors, $slice[0], $slice[1] ),
			);
		}

		return count( $map );
	}

	/**
	 * Hand over primed vectors for this post, once. Keyed by content hash so a post edited
	 * between priming and indexing is re-embedded rather than given stale vectors.
	 */
	protected static function take_primed( $post_id, $content_hash ) {
		$pid = (int) $post_id;
		if ( ! isset( self::$primed[ $pid ] ) ) {
			return null;
		}
		$entry = self::$primed[ $pid ];
		unset( self::$primed[ $pid ] ); // one-shot; keeps memory flat over a long tick
		return ( $entry['hash'] === $content_hash ) ? $entry['vectors'] : null;
	}

	/**
	 * The texts a post would send for embedding, or null when there is nothing to do.
	 * Shared by index_post() and prime_embeddings() so both agree on what gets embedded.
	 *
	 * @return array{hash:string,texts:string[]}|null
	 */
	protected static function prepare_embed_input( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! $post || 'publish' !== $post->post_status || 'post' !== $post->post_type ) {
			return null;
		}
		$passages = self::split_passages( $post->post_content );
		if ( empty( $passages ) ) {
			return null;
		}
		$title = trim( wp_strip_all_tags( (string) $post->post_title ) );
		$hash  = md5( $title . '|' . implode( '|', $passages ) );

		if ( self::is_up_to_date( (int) $post_id, $hash ) ) {
			return null;
		}

		return array(
			'hash'  => $hash,
			'texts' => array_merge( array( $title ), $passages ),
		);
	}

	/**
	 * Already indexed at this exact content, with passages really stored behind it.
	 * The passage check matters: a recorded count with no rows is the state that makes a post
	 * look indexed while being unable to host any link.
	 */
	protected static function is_up_to_date( $post_id, $content_hash ) {
		global $wpdb;
		$existing = self::meta( $post_id );
		if ( ! $existing || (string) $existing->content_hash !== $content_hash || (int) $existing->passage_count < 1 ) {
			return false;
		}
		$actual = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM " . AIIL_DB::passages_table() . " WHERE post_id = %d AND blog_id = %d",
				(int) $post_id,
				get_current_blog_id()
			)
		);
		return $actual > 0;
	}

	public static function delete( $post_id ) {
		global $wpdb;
		$blog_id = get_current_blog_id();
		$wpdb->delete( AIIL_DB::posts_table(), array( 'post_id' => (int) $post_id, 'blog_id' => $blog_id ) );
		$wpdb->delete( AIIL_DB::passages_table(), array( 'post_id' => (int) $post_id, 'blog_id' => $blog_id ) );
	}

	public static function meta( $post_id ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM " . AIIL_DB::posts_table() . " WHERE post_id = %d AND blog_id = %d",
				(int) $post_id,
				get_current_blog_id()
			)
		);
	}

	/** Passage rows (with decoded vectors) for a post. */
	public static function passages( $post_id ) {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				// Do NOT alias these back to `text` / `vector`: VECTOR is reserved in MySQL 9 /
				// MariaDB 11.7 even as a column ALIAS, which makes the whole SELECT a syntax
				// error and silently returns no passages. Callers use the real column names.
				"SELECT id, idx, passage_text, embedding FROM " . AIIL_DB::passages_table() . " WHERE post_id = %d AND blog_id = %d ORDER BY idx ASC",
				(int) $post_id,
				get_current_blog_id()
			)
		);
	}

	/**
	 * Queue every published post for indexing.
	 *
	 * @return int
	 */
	/**
	 * Queue every published post for indexing.
	 *
	 * @param bool $index_only Build embeddings only, without generating link suggestions for the
	 *                         existing library. Use this when you only want NEW posts to be
	 *                         linked: the old posts still need vectors so a new post can be
	 *                         matched against them, but nothing is proposed for them.
	 * @return int
	 */
	public static function enqueue_all( $index_only = false ) {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = %s AND post_type = %s ORDER BY ID ASC",
				'publish',
				'post'
			)
		);
		$payload = $index_only ? array( 'index_only' => 1 ) : array();
		foreach ( $ids as $id ) {
			AIIL_Queue::enqueue( AIIL_Queue::JOB_INDEX_POST, (int) $id, $payload );
		}
		AIIL_Logger::info( 'Enqueued indexing', array( 'count' => count( $ids ), 'index_only' => (bool) $index_only ) );
		return count( $ids );
	}
}
