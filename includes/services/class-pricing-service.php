<?php
namespace EscapeManager\Services;

use EscapeManager\Repositories\Tariff_Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calcolo prezzo: cerca la tariffa che matcha numero giocatori (per stanza o globale).
 * Ritorna importo in CENTESIMI.
 */
final class Pricing_Service {

	public function __construct(
		private Tariff_Repository $tariffs = new Tariff_Repository(),
		private ?Promocode_Service $promocodes = null,
		private ?Voucher_Service $vouchers = null
	) {
		$this->promocodes ??= new Promocode_Service();
		$this->vouchers   ??= new Voucher_Service();
	}

	/** Tipi evento che richiedono il nome del festeggiato e danno diritto allo sconto "1 gratis". */
	public const CELEBRATIONS = array( 'compleanno', 'addio_celibato', 'addio_nubilato' );

	/**
	 * Prezzo per adulto in base alla dimensione del gruppo PAGANTE (adulti + ragazzi ridotti).
	 * Con stanza e giornata applica anche la tariffa propria della stanza (vedi room_price_floor).
	 */
	public function price_per_adult( int $group_size, int $room_id = 0, string $giornata = '' ): int {
		if ( $group_size >= 4 ) $fascia = (int) em_setting( 'em_price_adult_4plus', 2200 );
		elseif ( $group_size === 3 ) $fascia = (int) em_setting( 'em_price_adult_3', 2500 );
		elseif ( $group_size === 2 ) $fascia = (int) em_setting( 'em_price_adult_2', 3000 );
		else $fascia = (int) em_setting( 'em_price_adult_4plus', 2200 );
		$stanza = $this->room_price_floor( $room_id, $giornata );
		return null === $stanza ? $fascia : max( $stanza, $fascia );
	}

	/**
	 * ══════════════════════════════════════════════════════════════════════
	 * §Myers a 25 € 2026-12-14 — TARIFFA PER STANZA, DA UNA GIORNATA IN POI.
	 * ══════════════════════════════════════════════════════════════════════
	 *
	 * Deciso dal titolare il 14/12: «da lunedì 21 dicembre il prezzo per
	 * Michael Myers sarà di 25 euro a persona, minimo 4 persone; fino a
	 * domenica resta 22».
	 *
	 * Impostazione `em_room_price_rules`: elenco di
	 * { room_id, from: 'YYYY-MM-DD', cents } — da quella GIORNATA OPERATIVA in
	 * poi, in quella stanza, si paga almeno `cents` a persona. È un pavimento
	 * sulle fasce, non le sostituisce: in due si pagano comunque i 30 €.
	 *
	 * ⚠️ Lo stesso numero è scritto nel gestionale (`lib/pricing/turno.ts`,
	 *    TARIFFE_STANZA), che rifà il conto al check-in: vanno cambiati insieme.
	 * ⚠️ Il preventivo si calcola al momento della prenotazione e il totale
	 *    resta salvato: chi aveva già prenotato a 22 € non viene toccato.
	 */
	public function room_price_floor( int $room_id, string $giornata ): ?int {
		if ( $room_id <= 0 || '' === $giornata ) {
			return null;
		}
		$regole = em_setting( 'em_room_price_rules', array(
			array( 'room_id' => 9, 'from' => '2026-12-21', 'cents' => 2500 ), // Michael Myers
		) );
		if ( ! is_array( $regole ) ) {
			return null;
		}
		$trovata = null;
		foreach ( $regole as $r ) {
			$r = (array) $r;
			if ( (int) ( $r['room_id'] ?? 0 ) !== $room_id ) continue;
			$dal = (string) ( $r['from'] ?? '' );
			if ( '' !== $dal && $giornata < $dal ) continue;
			$cents = (int) ( $r['cents'] ?? 0 );
			if ( $cents > 0 ) $trovata = $cents;
		}
		return $trovata;
	}

	/**
	 * Giornata OPERATIVA del turno (YYYY-MM-DD, fuso EM): le fasce prima delle
	 * 05:00 appartengono alla serata prima, come nel gestionale.
	 *
	 * Accetta `start_datetime` con fuso (ISO del widget, «2026-12-21T00:30:00+01:00»)
	 * o senza (orario UTC del blocco, «2026-12-20 23:30:00»); in mancanza usa
	 * `game_date` così com'è.
	 */
	public function giornata_operativa( array $in ): string {
		$tz    = new \DateTimeZone( (string) em_setting( 'em_timezone', 'Europe/Rome' ) ?: 'Europe/Rome' );
		$start = trim( (string) ( $in['start_datetime'] ?? '' ) );
		if ( '' !== $start ) {
			try {
				$ha_fuso = (bool) preg_match( '/(Z|[+-]\d{2}:?\d{2})$/', $start );
				$dt      = $ha_fuso
					? new \DateTimeImmutable( $start )
					: new \DateTimeImmutable( $start, new \DateTimeZone( 'UTC' ) );
				$dt = $dt->setTimezone( $tz );
				if ( (int) $dt->format( 'G' ) < 5 ) {
					$dt = $dt->modify( '-1 day' );
				}
				return $dt->format( 'Y-m-d' );
			} catch ( \Exception $e ) {
				// si ripiega su game_date
			}
		}
		$g = substr( (string) ( $in['game_date'] ?? '' ), 0, 10 );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $g ) ? $g : '';
	}

	/**
	 * Preventivo a fasce d'età + evento (stessa logica del check-in Sottoscacco).
	 * Importi in CENTESIMI. Non tocca il DB: usabile sia per il quote live sia alla conferma.
	 *
	 * @param array $in adults, children_reduced (7-12), children_free (0-6),
	 *                  event_type, addon_gift (bool), promocode, voucher_code
	 */
	public function quote_event( array $in ): array {
		$adults   = max( 0, (int) ( $in['adults'] ?? 0 ) );
		$reduced  = max( 0, (int) ( $in['children_reduced'] ?? 0 ) );
		$free     = max( 0, (int) ( $in['children_free'] ?? 0 ) );
		$event    = (string) ( $in['event_type'] ?? 'standard' );
		$group    = $adults + $reduced;
		$players  = $adults + $reduced + $free;

		// §Myers a 25 € 2026-12-14 — stanza + giornata per la tariffa di stanza.
		$room_id_q      = (int) ( $in['room_id'] ?? 0 );
		$giornata_q     = $this->giornata_operativa( $in );
		$ppa            = $this->price_per_adult( $group, $room_id_q, $giornata_q );
		$child_reduced  = (int) em_setting( 'em_price_child_reduced', 1500 );
		$subtotal       = $adults * $ppa + $reduced * $child_reduced;

		/*
		 * ══════════════════════════════════════════════════════════════════════
		 * 🚨 §Il minimo di 60 € non si spegne 2026-09-29 — IL SITO HA VENDUTO
		 *    UNA PARTITA A 22 €.
		 * ══════════════════════════════════════════════════════════════════════
		 *
		 * Segnalato dal titolare: «hanno prenotato un adulto e un bambino, il
		 * sito ha detto 22 €, un'altra 45 €; poi sono venuti qua e gli abbiamo
		 * chiesto 60 € — abbiamo fatto una figuraccia». La regola di casa è
		 * netta: «la giocata minima è 60 € senza sconti, a prescindere da che
		 * tipo di persone sono».
		 *
		 * 🚨 La regola c'era ed era scritta bene. A spegnerla è stata una
		 * IMPOSTAZIONE SALVATA VUOTA: `get_option` restituisce il valore di
		 * riserva solo se la voce NON ESISTE, mentre una voce che esiste con
		 * dentro '' torna '' — e `(int) ''` fa 0, che qui voleva dire «nessun
		 * minimo». In produzione `min_booking_cents` valeva 0 da chissà quando,
		 * e nessuno poteva accorgersene: il widget, che leggeva lo stesso
		 * numero con `|| 6000`, continuava a PROMETTERE il minimo allo step
		 * «Quanti siete?». Prometteva 60 e il riepilogo chiedeva 22.
		 *
		 * ⚠️ Quindi zero non vuol più dire «nessun minimo»: vuol dire «non
		 * configurato», e si usa il minimo di riserva. Un prezzo di listino non
		 * è il genere di cosa che deve potersi disattivare per distrazione —
		 * per cambiarlo si scrive un numero, e il numero si vede.
		 *
		 * ⚠️ E il minimo non guarda più l'ETÀ di chi gioca. Prima si arrotondava
		 * solo se c'era almeno un adulto, e un gruppo di soli ragazzi veniva
		 * RESPINTO con «aggiungi un adulto»: due regole diverse — quanto costa e
		 * chi può entrare — impastate in una sola. Quanto costa lo dice questa
		 * riga: sotto il minimo si paga il minimo, chiunque tu sia. Chi può
		 * giocare resta deciso da `kidsOk` nel widget (i bimbi 0-6 non possono
		 * essere la maggioranza), che è il posto giusto.
		 */
		$min_cents      = (int) em_setting( 'em_min_booking_cents', 6000 );
		if ( $min_cents <= 0 ) {
			$min_cents = 6000;
		}
		$below_minimum  = false;
		$min_applied    = false;
		if ( $subtotal > 0 && $subtotal < $min_cents ) {
			$subtotal    = $min_cents;
			$min_applied = true;
		}

		// §Ripristino 2026-07-23 — Sconto celebrazione: per compleanno / addio
		// celibato / nubilato, se i giocatori totali ≥ soglia (default 6), una
		// persona non paga (−€22). Il festeggiato è gratis. Sotto la soglia nessuno
		// sconto. event_discount alimenta il totale, celeb_eligible pilota il widget.
		$threshold      = (int) em_setting( 'em_celebration_threshold', 6 );
		$celeb_discount = (int) em_setting( 'em_celebration_discount', 2200 );
		// §Myers a 25 € 2026-12-14 — il festeggiato non paga la SUA quota: nelle
		// stanze con tariffa propria lo sconto sale a quella tariffa.
		$floor_q = $this->room_price_floor( $room_id_q, $giornata_q );
		if ( null !== $floor_q ) {
			$celeb_discount = max( $celeb_discount, $floor_q );
		}
		$is_celebration = in_array( $event, self::CELEBRATIONS, true );
		$celeb_eligible = $is_celebration && $players >= $threshold;
		$event_discount = $celeb_eligible ? min( $subtotal, $celeb_discount ) : 0;

		// Add-on legacy (es. regalo) — mantenuto per compatibilità.
		$addons = ! empty( $in['addon_gift'] ) ? (int) em_setting( 'em_addon_gift', 500 ) : 0;

		// §extras — servizi extra "Rendi speciale il tuo evento". Prezzo AUTOREVOLE
		// preso dal DB per id (mai dal client). Solo extra attivi.
		$extras_total = 0;
		$extras_out   = array();
		$extra_ids    = isset( $in['extras'] ) && is_array( $in['extras'] ) ? $in['extras'] : array();
		if ( ! empty( $extra_ids ) ) {
			$rows = ( new \EscapeManager\Repositories\Event_Extra_Repository() )->find_many( $extra_ids );
			foreach ( $rows as $r ) {
				if ( empty( $r['is_active'] ) ) {
					continue;
				}
				$extras_total += (int) $r['price_cents'];
				$extras_out[]  = array( 'id' => (int) $r['id'], 'title' => $r['title'], 'price_cents' => (int) $r['price_cents'] );
			}
		}

		// §Promo periodo — sconto % sui turni GIOCATI in un intervallo di date, su
		// stanze scelte. Applicato al costo giocatori al netto dello sconto evento,
		// PRIMA di eventuali promocode/voucher. Vedi impostazioni em_promo_*.
		$promo_base = max( 0, $subtotal - $event_discount );
		$seasonal_discount = 0;
		$seasonal_percent  = 0;
		if ( em_setting( 'em_promo_enabled', false ) ) {
			$pct   = max( 0, min( 100, (int) em_setting( 'em_promo_percent', 0 ) ) );
			$from  = (string) em_setting( 'em_promo_from', '' );
			$to    = (string) em_setting( 'em_promo_to', '' );
			$rooms = em_setting( 'em_promo_rooms', array() );
			$rooms = is_array( $rooms ) ? array_map( 'intval', $rooms ) : array();
			$room_id   = (int) ( $in['room_id'] ?? 0 );
			// Data del turno (YYYY-MM-DD): preferisci game_date esplicita, poi start_datetime.
			$game_date = (string) ( $in['game_date'] ?? '' );
			if ( '' === $game_date ) { $game_date = substr( (string) ( $in['start_datetime'] ?? '' ), 0, 10 ); }
			$in_range = $game_date && $from && $to && $game_date >= $from && $game_date <= $to;
			$room_ok  = ! empty( $rooms ) && in_array( $room_id, $rooms, true );
			if ( $pct > 0 && $in_range && $room_ok ) {
				$seasonal_percent  = $pct;
				$seasonal_discount = (int) round( $promo_base * $pct / 100 );
			}
		}
		$after_seasonal = max( 0, $promo_base - $seasonal_discount );

		// Promo/voucher applicati DOPO lo sconto periodo. Campo unico "codice":
		// si prova prima come promocode, poi come voucher.
		$code = $in['code'] ?? $in['discount_code'] ?? $in['promocode'] ?? $in['voucher_code'] ?? null;
		$code_discount = 0;
		$out = array();
		if ( ! empty( $code ) ) {
			$r = $this->promocodes->validate_and_compute( (string) $code, $after_seasonal );
			if ( ! is_wp_error( $r ) ) {
				$code_discount = $r['discount_cents']; $out['promocode_id'] = $r['promocode_id']; $out['applied_code'] = $r['code'];
			} else {
				$r = $this->vouchers->validate_and_compute( (string) $code, $after_seasonal );
				if ( ! is_wp_error( $r ) ) { $code_discount = $r['discount_cents']; $out['voucher_id'] = $r['voucher_id']; $out['applied_code'] = $r['code']; }
			}
		}

		$total = max( 0, $after_seasonal - $code_discount ) + $addons + $extras_total;

		return array_merge( array(
			'adults'              => $adults,
			'children_reduced'    => $reduced,
			'children_free'       => $free,
			'total_players'       => $players,
			'price_per_adult'     => $ppa,
			'child_reduced_price' => $child_reduced,
			'subtotal_cents'      => $subtotal,
			'event_type'          => $event,
			'is_celebration'      => $is_celebration,
			'celebration_threshold' => $threshold,
			'celebration_eligible'  => $celeb_eligible,
			'event_discount_cents'  => $event_discount,
			'seasonal_discount_cents' => $seasonal_discount,
			'seasonal_percent'        => $seasonal_percent,
			'addons_cents'        => $addons,
			'extras_cents'        => $extras_total,
			'extras'              => $extras_out,
			'code_discount_cents' => $code_discount,
			'total_cents'         => $total,
			'min_booking_cents'   => $min_cents,
			'min_charge_applied'  => $min_applied,
			'below_minimum'       => $below_minimum,
		), $out );
	}

	public function calculate( int $room_id, int $total_players ): int {
		$matches = $this->tariffs->for_room( $room_id );
		usort( $matches, static fn( $a, $b ) => ( $b['room_id'] ? 1 : 0 ) <=> ( $a['room_id'] ? 1 : 0 ) );

		foreach ( $matches as $t ) {
			if ( $total_players >= (int) $t['min_players'] && $total_players <= (int) $t['max_players'] ) {
				if ( $t['price_type'] === 'per_person' ) {
					return (int) $t['price_per_person'] * $total_players;
				}
				return (int) $t['fixed_price'];
			}
		}
		return 0;
	}

	/**
	 * Calcola con eventuale sconto promocode/voucher applicato.
	 *
	 * @return array{
	 *   base_cents:int, discount_cents:int, total_cents:int,
	 *   promocode_id?:int, voucher_id?:int, applied_code?:string
	 * }
	 */
	public function calculate_with_discounts( int $room_id, int $total_players, ?string $promocode = null, ?string $voucher_code = null ): array {
		$base    = $this->calculate( $room_id, $total_players );
		$out     = array( 'base_cents' => $base, 'discount_cents' => 0, 'total_cents' => $base );

		if ( $promocode ) {
			$r = $this->promocodes->validate_and_compute( $promocode, $base );
			if ( ! is_wp_error( $r ) ) {
				$out['discount_cents'] += $r['discount_cents'];
				$out['total_cents']    -= $r['discount_cents'];
				$out['promocode_id']    = $r['promocode_id'];
				$out['applied_code']    = $r['code'];
			}
		} elseif ( $voucher_code ) {
			$r = $this->vouchers->validate_and_compute( $voucher_code, $base );
			if ( ! is_wp_error( $r ) ) {
				$out['discount_cents'] += $r['discount_cents'];
				$out['total_cents']    -= $r['discount_cents'];
				$out['voucher_id']      = $r['voucher_id'];
				$out['applied_code']    = $r['code'];
			}
		}

		$out['total_cents'] = max( 0, $out['total_cents'] );
		return $out;
	}
}
