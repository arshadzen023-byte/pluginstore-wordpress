# ARK App Designer — WordPress component contract

This file documents the server half of the native Designer component lifecycle. The Flutter-side map is in `ark-native-commerce-platform/docs/ARK_DESIGNER_COMPONENT_CONTRACT.md`.

## One-minute wiring map

```text
ARK App Designer Flutter picker
  lib/designer_component_catalog.dart
       │ selected layout -> stable designer_component_type
       ▼
DesignerComponent.toPublishedSection()
       │ flat fields + nested legacy properties + layout aliases
       ▼
POST /wp-json/ark-designer/v1/studio/publish
       │ REST nonce + manage_options
       ▼
ARK_App_Designer::sanitize_config()
  wp-content/plugins/ark-app-designer/ark-app-designer.php
       │
       ├─ preserve designer_component_type (identity)
       ├─ normalize type (shared storage renderer)
       ├─ validate catalog allow-list
       ├─ normalize bounded dimensions / colours / toggles
       ├─ persist Banner slides to SQL slider tables
       ▼
ark_app_designer_published option
       │ published_config is returned for round-trip validation
       ▼
GET /wp-json/ark-designer/v1/config
       │
       ▼
GlowHit Flutter native renderer
```

Important distinction: `type` is allowed to identify a shared storage/native renderer; `designer_component_type` is the stable component selected in the Designer. Do not overwrite the latter while aliasing the former.

## Component identity contract

| Family | Stable Designer roles | Shared stored renderer |
|---|---|---|
| Banner | `banner_grid`, `banner_list`, `banner_scroll`, `banner_slider` | `ark_live_slider` |
| Category | `category_grid`, `category_list`, `category_list_tile`, `category_slider`, `category_scroll` | `category_grid` |
| Product collections | `product_grid`, `product_carousel`, `product_list`, `product_scroll` | `product_grid` or `product_carousel` |
| Product detail page | `product_gallery`, `product_details`, `product_description`, `product_attributes` | Same native role |

Legacy aliases accepted:
- `product_slider` → `product_carousel` in Flutter serialization.
- `product_specs` remains accepted as the legacy name for product attributes.
- Banner and Category variants keep the explicit role even when their stored `type` is shared.

## Pages

The server retains the fixed page keys `home`, `search`, `categories`, `wishlist`, `product`, `account`, plus validated `custom_*` pages. Every page has its own `sections[]` array. Do not migrate components into a global shared page list.

Banner, Category and Product collection sections can be saved on any configured page. Native Product detail roles can be placed on any configured page. The Product page uses its current product context; on Home/Search/Categories/Wishlist/Account the Flutter renderer resolves the first WooCommerce product matching the component's configured source/filter.

## Property groups and normalization

- Color: `section_background`, `text_color`, `card_background`, `title_background_color`.
- Title: `title`, `description`, `show_title`, `countdown_enabled`, `countdown_time`, `title_font_size`, `title_font_weight`, `title_text_align`.
- Padding/Margin: the four independent `padding_*` and `margin_*` edge values.
- Dimension: `height_px`, `width_pct`, `max_width_px`, `main_axis_spacing`, `cross_axis_spacing`, `corner_radius`, `horizontal`, `columns`, `card_aspect_ratio`, `card_depth`, `limit`.
- Settings: `visible`, category parent/show-all, product source/filter, Product collection image/title/price/discount/Wishlist/Share/Add-to-Cart toggles.
- Children: `children[]`, Media Library attachment IDs, image URLs and safe link destinations. Banner slides are copied into the SQL slider tables.
- Style: colors, title font, card style, radius/depth, animations, dots/arrows, autoplay, interval, fade/transition and pause settings.

Product collection sizing has two different concepts:
- `width` / `width_pct`: component section shell width.
- `card_width` (legacy alias `view_fraction`): individual product tile width fraction. It is clamped to 0.32–0.82. Never derive tile width from section width.

Explicit boolean `false` must survive. Use `array_key_exists` when choosing a default; `isset` and `empty` can collapse explicit false into the default.

## Publish/read-back rules

1. Preserve section `id` and `designer_component_type`.
2. Validate the role using `component_catalog()` before persisting.
3. Normalize storage `type` without changing the stable role.
4. Promote nested legacy `properties` only when a matching root key is absent.
5. Keep explicit false toggles false.
6. Bound numeric and color values on the server; publish the normalized value back.
7. Return both `published_config` and `config` from the Publish endpoint.
8. Flutter compares the entire requested component snapshot with this returned document. If the server changes a field, fix the serializer/sanitizer contract; do not suppress the mismatch.

## Tests / CI

`tests/component-publish-contract-test.php` checks the role catalog, role preservation, independent Product tile width, role-specific sanitizer branches, false toggles and Publish response.

Workflow `.github/workflows/validate-ark-designer.yml` runs:
- PHP syntax check for ARK App Designer.
- Node syntax check for `assets/admin.js`.
- Existing Designer persistence smoke test.
- This component publish contract test.
- Plugin ZIP packaging as an Actions artifact.

A passing workflow does not replace a real WordPress staging Publish/read-back test and an installed GlowHit device comparison.


## Category and dimension defaults

Category keeps `parent_category_id` (remembered parent selection) separate from
`category_id` (effective query). `show_all_categories` defaults to `false`;
only explicit ON resets the effective category ID to zero. The item limit accepts
`fixed_grid_view_count` as an alias and is bounded to 1–100.

The native layout keys normalize server-side from canonical and legacy inputs:
`height` → `height_px`, `width` → `width_pct`,
`max_cross_axis_extent` → `max_width_px`,
`border_radius` → `corner_radius`, `columns` → `cross_axis_count`,
`card_aspect_ratio` → `cross_aspect_ratio`, `card_depth` → `elevation`,
and `limit` → `fixed_grid_view_count`. Main/cross-axis spacing, edge padding,
margins and the explicit horizontal boolean are retained and bounded before the
published JSON is returned.
