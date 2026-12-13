# Live Site Notes - `meditaj.com`

Checked `https://meditaj.com` on Dec 13, 2026.

## Overview

`https://meditaj.com` ("Meditaj - Online Doctor Consultation in Chattogram") runs on WordPress with the **Astra** theme, **Elementor / Elementor Pro** (`essential-addons-for-elementor-lite`, `elementskit`), **WooCommerce**, **Rank Math SEO**, **Wordfence**, **LiteSpeed Cache**, and **WP Mail SMTP**.

## Plugins powering the portal

1. **EG Care (`eg-care.php`, v1.5.0 - root of this repo):**
   - Registers the `doctors` CPT and `/wp-json/eg-care/v1` API (34 routes covering specialties, doctor slots, appointments, Agora video tokens, incoming calls, SSLCommerz webhook, instant doctor duty requests, family members, and prescriptions).
   - Powers `/instant-mbbs-doctor/`, `/doctor-dashboard/`, `/patient-profile/`, `/appointment/`, `/sign-in/`, and `/sign-up/`.
2. **E-Care Health Services (`ecare-health-services/`, v1.4.0 - included subfolder):**
   - Handles lab test catalog, lab cart/checkout, home sample collection, caregiver bookings, and ambulance dispatch (`/all-lab-tests/`, `/home-lab-test/`, `/lab-cart/`, `/lab-tests/`, `/ambulance-registration/`).
3. **Meditaj Pharmacy (`https://pharmacy.meditaj.com`):**
   - Separate WooCommerce + Woodmart + WCFM multivendor pharmacy site linked from `/meditaj-pharmacy/`.
