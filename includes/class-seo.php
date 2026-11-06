<?php
/**
 * What search engines are told about EG Care's own pages.
 *
 * @package EG Care
 */

namespace EGCare;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Teaches Rank Math about the pages only this plugin understands.
 *
 * Rank Math sees /doctor-booking/?eg_specialty=cardiology as the booking page
 * with a query string on it, so it gives every specialty the booking page's
 * title and points their canonical at the unfiltered list. To a search engine
 * that means there is no cardiology page at all. The same blind spot leaves a
 * doctor's profile titled with nothing but a name, and lists profiles nobody
 * has verified yet.
 *
 * Everything here is a Rank Math filter, so with Rank Math switched off this
 * class does nothing. A title or description an editor typed into Rank Math
 * always wins over the generated one.
 */
class Seo {

	/**
	 * The organisation's contact details, for the schema publisher.
	 *
	 * Rank Math's free edition has no field for these. Override with the
	 * eg_care_seo_organization filter rather than editing them here.
	 */
	const PHONE   = '+8801713241485';
	const EMAIL   = 'info@meditaj.com';
	const CITY    = 'Chattogram';
	const COUNTRY = 'BD';

	/**
	 * Approved doctor IDs, read once per request.
	 *
	 * @var int[]|null
	 */
	private static $approved = null;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'rank_math/frontend/title', array( __CLASS__, 'title' ) );
		add_filter( 'rank_math/frontend/description', array( __CLASS__, 'description' ) );
		add_filter( 'rank_math/frontend/canonical', array( __CLASS__, 'canonical' ) );
		add_filter( 'rank_math/frontend/robots', array( __CLASS__, 'robots' ) );
		add_filter( 'rank_math/json_ld', array( __CLASS__, 'organization' ), 20, 2 );
		add_filter( 'rank_math/sitemap/entry', array( __CLASS__, 'sitemap_entry' ), 10, 3 );
		add_filter( 'rank_math/sitemap/post_type_archive_link', array( __CLASS__, 'sitemap_archive' ), 10, 2 );
	}

	/* ------------------------------------------------------------------
	 * Front-end tags
	 * ------------------------------------------------------------------ */

	/**
	 * Title tag.
	 *
	 * @param string $title What Rank Math would print.
	 * @return string
	 */
	public static function title( $title ) {
		$term = self::current_specialty();

		if ( $term ) {
			$custom = self::term_meta( $term, 'rank_math_title' );

			if ( '' !== $custom ) {
				return $custom;
			}

			return sprintf(
				/* translators: %s: specialty name, e.g. Cardiology. */
				__( '%s Doctors in Chattogram – Book Online', 'eg-care' ),
				$term->name
			) . self::suffix();
		}

		$doctor = self::current_doctor();

		if ( $doctor && '' === self::post_meta( $doctor, 'rank_math_title' ) ) {
			$specialty = self::doctor_specialty( $doctor );

			return self::doctor_name( $doctor )
				. ( $specialty ? ' – ' . $specialty : '' )
				. self::suffix();
		}

		return $title;
	}

	/**
	 * Meta description.
	 *
	 * @param string $description What Rank Math would print.
	 * @return string
	 */
	public static function description( $description ) {
		$term = self::current_specialty();

		if ( $term ) {
			$custom = self::term_meta( $term, 'rank_math_description' );

			if ( '' !== $custom ) {
				return $custom;
			}

			// The term's own description is the next thing an editor can set.
			$own = trim( wp_strip_all_tags( (string) $term->description ) );

			if ( '' !== $own ) {
				return $own;
			}

			return sprintf(
				/* translators: %s: specialty name, e.g. Cardiology. */
				__( 'Find %s doctors on Meditaj, check their available slots and book a video consultation online – from anywhere in Chattogram.', 'eg-care' ),
				$term->name
			);
		}

		$doctor = self::current_doctor();

		if ( $doctor && '' === self::post_meta( $doctor, 'rank_math_description' ) ) {
			$specialty = self::doctor_specialty( $doctor );

			return sprintf(
				/* translators: 1: doctor name with title, 2: ", Specialty" or empty. */
				__( 'Book a video consultation with %1$s%2$s on Meditaj. See available slots and consult online.', 'eg-care' ),
				self::doctor_name( $doctor ),
				$specialty ? ', ' . $specialty : ''
			);
		}

		return $description;
	}

	/**
	 * Canonical URL.
	 *
	 * A specialty view points at itself, stripped of anything else on the
	 * query string, instead of at the unfiltered list.
	 *
	 * @param string $canonical What Rank Math would print.
	 * @return string
	 */
	public static function canonical( $canonical ) {
		$term = self::current_specialty();

		if ( $term ) {
			return self::specialty_url( $term );
		}

		return $canonical;
	}

	/**
	 * Robots meta.
	 *
	 * A doctor whose profile has not been approved is not someone to send a
	 * patient to from a search result.
	 *
	 * @param array $robots What Rank Math would print.
	 * @return array
	 */
	public static function robots( $robots ) {
		$doctor = self::current_doctor( false );

		if ( $doctor && ! self::is_approved( $doctor->ID ) ) {
			$robots          = (array) $robots;
			$robots['index'] = 'noindex';
		}

		return $robots;
	}

	/**
	 * Fill in the schema publisher Rank Math's free edition leaves bare.
	 *
	 * Runs after Rank Math has added the publisher (priority 10) and before it
	 * links the entities together (priority 99).
	 *
	 * @param array $data   JSON-LD entities, keyed.
	 * @param mixed $jsonld Rank Math's JsonLD instance; unused.
	 * @return array
	 */
	public static function organization( $data, $jsonld = null ) {
		unset( $jsonld );

		if ( empty( $data['publisher'] ) || ! is_array( $data['publisher'] ) ) {
			return $data;
		}

		// Only an organisation. If the site is ever set to represent a person,
		// a telephone and a medical type would be wrong on them.
		if ( 'Organization' !== ( isset( $data['publisher']['@type'] ) ? $data['publisher']['@type'] : '' ) ) {
			return $data;
		}

		/**
		 * Filter the organisation details added to the schema publisher.
		 *
		 * @param array $details telephone, email, city, country, type.
		 */
		$details = apply_filters(
			'eg_care_seo_organization',
			array(
				'type'      => 'MedicalOrganization',
				'telephone' => self::PHONE,
				'email'     => self::EMAIL,
				'city'      => self::CITY,
				'country'   => self::COUNTRY,
			)
		);

		if ( ! empty( $details['type'] ) ) {
			$data['publisher']['@type'] = $details['type'];
		}

		if ( ! empty( $details['telephone'] ) ) {
			$data['publisher']['telephone'] = $details['telephone'];
		}

		if ( ! empty( $details['email'] ) ) {
			$data['publisher']['email'] = $details['email'];
		}

		if ( ! empty( $details['city'] ) ) {
			$data['publisher']['address'] = array_filter(
				array(
					'@type'           => 'PostalAddress',
					'addressLocality' => $details['city'],
					'addressCountry'  => isset( $details['country'] ) ? $details['country'] : '',
				)
			);
		}

		return $data;
	}

	/* ------------------------------------------------------------------
	 * Sitemap
	 * ------------------------------------------------------------------ */

	/**
	 * Adjust one sitemap entry.
	 *
	 * A specialty's own address only redirects (see SpecialtyArchive), so the
	 * sitemap lists the page it lands on instead. A doctor who has not been
	 * approved is left out.
	 *
	 * @param array|false $url    Entry, with 'loc'.
	 * @param string      $type   'post', 'term' or 'user'.
	 * @param object      $object The post, term or user.
	 * @return array|false
	 */
	public static function sitemap_entry( $url, $type, $object ) {
		if ( ! is_array( $url ) ) {
			return $url;
		}

		if ( 'term' === $type && $object instanceof \WP_Term && 'specialty' === $object->taxonomy ) {
			$target = self::specialty_url( $object );

			if ( '' === $target ) {
				return false;
			}

			$url['loc'] = $target;

			return $url;
		}

		if ( 'post' === $type && $object instanceof \WP_Post && 'doctors' === $object->post_type ) {
			return self::is_approved( $object->ID ) ? $url : false;
		}

		return $url;
	}

	/**
	 * Keep the doctors archive out of the sitemap.
	 *
	 * /doctors/ redirects to the booking page, and a sitemap should list
	 * addresses, not redirects.
	 *
	 * @param string|false $archive_url Archive URL.
	 * @param string       $post_type   Post type.
	 * @return string|false
	 */
	public static function sitemap_archive( $archive_url, $post_type ) {
		return 'doctors' === $post_type ? false : $archive_url;
	}

	/* ------------------------------------------------------------------
	 * What page is this?
	 * ------------------------------------------------------------------ */

	/**
	 * The specialty being viewed on the booking page, if any.
	 *
	 * @return \WP_Term|null
	 */
	public static function current_specialty() {
		if ( empty( $_GET['eg_specialty'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
			return null;
		}

		if ( ! self::is_booking_page() ) {
			return null;
		}

		$slug = sanitize_title( wp_unslash( $_GET['eg_specialty'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$term = get_term_by( 'slug', $slug, 'specialty' );

		return $term instanceof \WP_Term ? $term : null;
	}

	/**
	 * Whether the current request is the doctor list.
	 *
	 * @return bool
	 */
	private static function is_booking_page() {
		if ( ! is_singular() ) {
			return false;
		}

		$list = Shortcodes::page_with_shortcode( 'eg_care_booking_flow' );

		if ( '' === $list ) {
			return false;
		}

		$here = get_permalink( get_queried_object_id() );

		return $here && untrailingslashit( $here ) === untrailingslashit( $list );
	}

	/**
	 * The doctor whose profile this is.
	 *
	 * @param bool $approved_only Only return an approved doctor.
	 * @return \WP_Post|null
	 */
	private static function current_doctor( $approved_only = true ) {
		if ( ! is_singular( 'doctors' ) ) {
			return null;
		}

		$post = get_queried_object();

		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		if ( $approved_only && ! self::is_approved( $post->ID ) ) {
			return null;
		}

		return $post;
	}

	/* ------------------------------------------------------------------
	 * Pieces
	 * ------------------------------------------------------------------ */

	/**
	 * Where a specialty's doctors are listed.
	 *
	 * @param \WP_Term $term Specialty.
	 * @return string URL, or an empty string when the site has no list page.
	 */
	public static function specialty_url( $term ) {
		$list = Shortcodes::page_with_shortcode( 'eg_care_booking_flow' );

		if ( '' === $list ) {
			return '';
		}

		// The same address SpecialtyArchive redirects to and the list itself
		// writes into the address bar: one URL for one result.
		return add_query_arg( 'eg_specialty', rawurlencode( $term->slug ), $list );
	}

	/**
	 * " | Meditaj", using Rank Math's own separator and organisation name.
	 *
	 * @return string
	 */
	private static function suffix() {
		$sep  = '|';
		$name = '';

		if ( class_exists( '\RankMath\Helper' ) ) {
			// Through Rank Math's own filter, as %sep% is, and decoded: the
			// setting may be stored as an entity, and the title is escaped
			// again on the way out.
			$sep  = (string) apply_filters( 'rank_math/settings/title_separator', \RankMath\Helper::get_settings( 'titles.title_separator' ) );
			$sep  = trim( html_entity_decode( $sep, ENT_QUOTES, 'UTF-8' ) );
			$name = (string) \RankMath\Helper::get_settings( 'titles.knowledgegraph_name' );
		}

		if ( '' === $name ) {
			$name = get_bloginfo( 'name' );
		}

		return ' ' . ( '' !== $sep ? $sep : '|' ) . ' ' . $name;
	}

	/**
	 * "Dr. Name", without doubling a title already in the name.
	 *
	 * @param \WP_Post $doctor Doctor post.
	 * @return string
	 */
	private static function doctor_name( $doctor ) {
		$name = trim( wp_strip_all_tags( get_the_title( $doctor ) ) );

		if ( preg_match( '/^(dr|prof|professor)\b\.?/i', $name ) ) {
			return $name;
		}

		return __( 'Dr.', 'eg-care' ) . ' ' . $name;
	}

	/**
	 * The doctor's first specialty, by name.
	 *
	 * @param \WP_Post $doctor Doctor post.
	 * @return string
	 */
	private static function doctor_specialty( $doctor ) {
		$terms = get_the_terms( $doctor->ID, 'specialty' );

		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return '';
		}

		return (string) $terms[0]->name;
	}

	/**
	 * Whether a doctor has been approved.
	 *
	 * One query per request, however many doctors a sitemap lists.
	 *
	 * @param int $doctor_id Doctor post ID.
	 * @return bool
	 */
	private static function is_approved( $doctor_id ) {
		if ( null === self::$approved ) {
			global $wpdb;

			$table = DB::get_table( 'doctors_meta' );

			self::$approved = array_map(
				'intval',
				(array) $wpdb->get_col(
					"SELECT post_id FROM $table WHERE verification_status = 'approved'" // phpcs:ignore WordPress.DB.PreparedSQL -- table name only.
				)
			);
		}

		return in_array( (int) $doctor_id, self::$approved, true );
	}

	/**
	 * A Rank Math field an editor filled in on a post, with its variables
	 * resolved.
	 *
	 * @param \WP_Post $post Post.
	 * @param string   $key  Meta key.
	 * @return string Empty when nothing was set.
	 */
	private static function post_meta( $post, $key ) {
		return self::resolve( (string) get_post_meta( $post->ID, $key, true ), $post );
	}

	/**
	 * A Rank Math field an editor filled in on a term, with its variables
	 * resolved.
	 *
	 * @param \WP_Term $term Term.
	 * @param string   $key  Meta key.
	 * @return string Empty when nothing was set.
	 */
	private static function term_meta( $term, $key ) {
		return self::resolve( (string) get_term_meta( $term->term_id, $key, true ), $term );
	}

	/**
	 * Resolve Rank Math %variables% in an editor's text.
	 *
	 * @param string $text   Text.
	 * @param object $object Post or term the variables refer to.
	 * @return string
	 */
	private static function resolve( $text, $object ) {
		$text = trim( $text );

		if ( '' !== $text && false !== strpos( $text, '%' ) && class_exists( '\RankMath\Helper' ) ) {
			$text = trim( (string) \RankMath\Helper::replace_vars( $text, $object ) );
		}

		return $text;
	}
}
