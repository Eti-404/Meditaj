# Live Site Analysis — Meditaj (`https://meditaj.com`)

**Target:** https://meditaj.com  
**Analyzed:** 2026-12-13

## 1. Platform Overview
`https://meditaj.com` is the main digital healthcare portal for **Meditaj** (*"Meditaj – Online Doctor Consultation in Chattogram"*), running **WordPress**, **Astra** (`astra`), **Elementor / Elementor Pro** (`essential-addons-for-elementor-lite`, `elementskit`), **WooCommerce**, **Rank Math SEO**, **Wordfence**, **LiteSpeed Cache**, and **WP Mail SMTP**.

## 2. Custom Plugin Ecosystem
1. **EG Care (`eg-care.php`, `v1.5.0` — this repository):**
   - Exposes REST namespace `/wp-json/eg-care/v1` with 34 endpoints covering `specialties`, `doctors`, `slots`, `schedule-days`, `appointments`, `video/token`, `calls/incoming`, `payment/init`, `payment/webhook/sslcommerz`, `instant-requests` (claim & duty toggle), `patient/me/family`, and `doctor/me/prescriptions` (+ templates & signature).
   - Registers custom post type `doctors` and powers pages `/instant-mbbs-doctor/`, `/doctor-dashboard/`, `/patient-profile/`, `/appointment/`, `/sign-in/`, `/sign-up/`.
2. **E-Care Health Services (`ecare-health-services/`, `v1.4.0` — included in this repository):**
   - Vendored in `ecare-health-services/` from `kamrulhasan2/ecare-health-services`; powers home lab test booking, lab catalogue, caregiver, and ambulance dispatch pages (`/all-lab-tests/`, `/home-lab-test/`, `/lab-cart/`, `/lab-tests/`, `/ambulance-registration/`).
3. **Meditaj Pharmacy (`https://pharmacy.meditaj.com` — separate subdomain/repo):**
   - Separate WooCommerce + Woodmart + WCFM multivendor pharmacy storefront linked via `/meditaj-pharmacy/`.

## 3. Live Frontend Snapshot (`/`)
- **Title:** `Meditaj – Online Doctor Consultation in Chattogram`
- **Meta Description:** `Talk to a doctor by video, book a specialist, order a home lab test, call an ambulance or hire a caregiver. Meditaj brings your healthcare into one place.`
- **H1:** `Consult with Top Doctors according to your specific need`
- **Key Sections:** Video consultation, specialty selector, medicine delivery, home lab tests, healthcare packages, nursing & caregiver support, 24/7 ambulance transport, and online portal onboarding.
