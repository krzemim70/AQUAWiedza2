import type { LimitNotice, ProTrialState } from '@/lib/proLevel';
import { mapLimitError } from '@/lib/proLevel';

export const DEFAULT_API_URL = 'http://localhost:8000';

export type BootstrapData = {
  enabled: boolean;
  min_app_version: string;
  consents: {
    version: string;
    required_documents: string[];
  };
  email_verification_required: boolean;
  social_login?: { google: boolean; apple: boolean };
  password_min_length: number;
  plans: {
    free: {
      tier: string;
      label: string;
      tank_limit: number | null;
      plan_limit: number | null;
      supplies_limit: number | null;
    };
    pro: {
      tier: string;
      label: string;
      tank_limit: number | null;
      plan_limit: number | null;
      supplies_limit: number | null;
      price_grosze: number;
      currency: string;
      period: string | null;
    };
  };
};

export type MobileDevice = {
  id: number;
  name: string;
  created_at: string | null;
  last_used_at: string | null;
  is_current: boolean;
};

export type UserProfile = {
  id: number;
  name: string;
  email: string;
  city: string | null;
  tier: string;
  plan: string;
  fishroom_ends_at: string | null;
  email_verified_at: string | null;
  consents_current: boolean;
  permissions?: Record<string, boolean>;
  trial?: ProTrialState;
};

export type ProTrialResponse = {
  user: UserProfile;
  trial: ProTrialState;
};

export type LoginPayload = {
  email: string;
  password: string;
  device_name: string;
};

export type SocialLoginPayload = {
  provider: 'google' | 'apple';
  id_token: string;
  device_name: string;
  full_name?: string;
};

export type LoginResponse = {
  token: string;
  token_type: string;
  device: MobileDevice;
  user: UserProfile;
};

export type RegisterPayload = {
  name: string;
  email: string;
  password: string;
  password_confirmation: string;
  terms: boolean;
  privacy: boolean;
  adult: boolean;
  newsletter: boolean;
};

export type RegisterResponse = {
  status: 'verification_required' | 'registered';
  message: string;
};

export type ConsentsPayload = {
  terms: boolean;
  privacy: boolean;
  adult: boolean;
  newsletter: boolean;
};

export type ConsentsResponse = {
  version: string;
  consents_current: boolean;
};

export type TankTypeValue =
  | 'Nano / Krewetkarium'
  | 'Ogólne / Towarzyskie'
  | 'Roślinne'
  | 'Biotop Twardowodny (Malawi/Tanganika)'
  | 'Specjalistyczne';

export type TankSizeBand = 'nano' | 'small' | 'medium' | 'large' | 'huge';

export type MeasurementMethodValue = 'strip' | 'drop' | 'meter' | 'sensor';

export type MeasurementParamKey =
  | 'ph'
  | 'temp_c'
  | 'kh'
  | 'gh'
  | 'no3'
  | 'po4'
  | 'no2'
  | 'nh4'
  | 'ec_us_cm';

export type MeasurementValuesMap = Record<MeasurementParamKey, number | null>;

export type MeasurementSummary = {
  id: number;
  measured_at: string | null;
  method: MeasurementMethodValue | string | null;
  values: Partial<MeasurementValuesMap>;
};

export type MeasurementItem = {
  id: number;
  tank_id: number;
  measured_at: string | null;
  source: string;
  method: MeasurementMethodValue | string | null;
  calibration_status: string | null;
  device_sensor_id: string | null;
  idempotency_key: string | null;
  values: Partial<MeasurementValuesMap>;
  warnings: string[];
};

export type MeasurementsListMeta = {
  full_history: boolean;
  limit: number;
};

export type MeasurementsListResponse = {
  data: MeasurementItem[];
  meta: MeasurementsListMeta;
};

export type TankSummary = {
  id: number;
  name: string;
  type: TankTypeValue | string;
  volume_liters: number | null;
  size_band: TankSizeBand | string | null;
  size_band_label: string | null;
  read_only?: boolean;
  read_only_message?: string | null;
  latest_measurement: MeasurementSummary | null;
};

export type TanksListMeta = {
  tank_count: number;
  tank_limit: number | null;
  can_add: boolean;
};

export type TanksListResponse = {
  data: TankSummary[];
  meta: TanksListMeta;
};

export type TankLivestockItem = {
  id: number;
  area: 'fauna' | 'flora' | string;
  catalog_id: string;
  name: string | null;
  quantity: number;
};

export type TankEquipmentItem = {
  id: number;
  area: string;
  catalog_id: string;
  name: string | null;
  quantity: number;
  installed_on: string | null;
};

export type TankDetail = TankSummary & {
  fish_size_band: string | null;
  temp_band: string | null;
  ph_band: string | null;
  notes: string | null;
  created_at: string | null;
  updated_at: string | null;
  livestock: TankLivestockItem[];
  equipment: TankEquipmentItem[];
};

export type CreateTankPayload = {
  name: string;
  type: TankTypeValue;
  volume_liters: number;
};

export type CreateMeasurementPayload = {
  idempotency_key: string;
  measured_at: string;
  method?: MeasurementMethodValue | null;
  values: Partial<Record<MeasurementParamKey, number | null>>;
};

export type EvidenceItem = {
  column: string;
  value: string;
  record_id: string;
  batch: string | number | null;
  source: string | null;
  text: string;
};

export type WaterHintProduct = {
  name: string;
  area: string;
  catalog_id: string;
  source_label: string | null;
  source_ref: string | null;
  evidence: EvidenceItem;
};

export type WaterHintItem = {
  parameter: string;
  message: string;
  review_stock: boolean;
  product_direction: string | null;
  product_block_reason: string | null;
  product: WaterHintProduct | null;
  evidence: EvidenceItem[];
};

export type WaterHintsReport = {
  measurement: MeasurementItem;
  age_in_days: number;
  stale: boolean;
  hints: WaterHintItem[];
  product: WaterHintProduct | null;
  product_block_reason: string | null;
};

export type SaveMeasurementResponse = {
  measurement: MeasurementItem;
  water_hints: WaterHintsReport | null;
};

export type TrendPointItem = {
  measured_at: string | null;
  value: number;
  method: string | null;
};

export type TrendRowItem = {
  measured_at: string | null;
  value: number;
  method_label: string | null;
  warnings: string[];
};

export type ParameterTrendItem = {
  parameter: string;
  label: string;
  point_count: number;
  min_points: number;
  enough_data: boolean;
  first_value: number | null;
  last_value: number | null;
  delta: number | null;
  rate_per_day: number | null;
  mixed_methods: boolean;
  has_unspecified_method: boolean;
  methods: string[];
  status_message: string | null;
  has_stock_range_support: boolean;
  stock_ranges: Array<{ min: number | null; max: number | null; label: string }>;
  points: TrendPointItem[];
  rows: TrendRowItem[];
};

export type MeasurementTrendsReport = {
  window_days: number;
  available_windows: number[];
  min_points: number;
  trends: ParameterTrendItem[];
};

export type SupplyUnitValue = 'ml' | 'g' | 'szt' | 'krople';

export type SupplyEventKindValue = 'use' | 'restock';

export type SupplyEventSourceValue = 'manual' | 'device';

export type SupplyEvidence = {
  source_kind: string;
  source_label: string;
  source_ref: string | null;
  quote: string;
  record_id: string;
  batch: string | number | null;
  verified_at: string | null;
  text: string;
};

export type SupplyDosage = {
  verified: boolean;
  dose_amount: number;
  unit: string;
  dose_per_liters: number | null;
  interval_days: number | null;
  evidence: SupplyEvidence;
};

export type BarcodePackageVariant = {
  ean: string;
  package_amount: number;
  unit: string;
  label: string | null;
};

export type BarcodeContraindication = {
  target: string;
  label: string;
  quote: string;
};

export type DeliveryOfferItem = {
  offer_id: number;
  shop_id: number;
  shop_name: string;
  shop_slug: string;
  location_city: string | null;
  variant: string | null;
  ean: string | null;
  price_grosze: number;
  delivery_fee_grosze: number;
  total_grosze: number;
  delivery_label: string;
  in_stock: boolean;
  offer_url: string;
};

export type BarcodeRecordInfo = {
  area: string;
  catalog_id: string;
  name: string;
  producer: string | null;
  category: string | null;
  thumbnail_url: string | null;
};

export type BarcodeLookupData = {
  code: string;
  format: 'EAN-13' | 'UPC-A' | string;
  record: BarcodeRecordInfo;
  package: BarcodePackageVariant | null;
  packages: BarcodePackageVariant[];
  dosage: SupplyDosage | null;
  dosage_missing_reason: string | null;
  contraindications: BarcodeContraindication[];
  contraindication_warning: string | null;
  offers: DeliveryOfferItem[];
  can_save_supply: boolean;
};

export type SupplyForecastData = {
  has_forecast: boolean;
  has_schedule: boolean;
  remaining_amount: number;
  dose_per_use: number | null;
  days_remaining: number | null;
  missing_data_reason: string | null;
  needs_tank_volume: boolean;
  low_stock: boolean;
};

export type SupplyItem = {
  read_only?: boolean;
  read_only_message?: string | null;
  id: number;
  tank_id: number;
  tank_name: string;
  tank_volume_liters: number | null;
  catalog_id: string;
  name: string | null;
  unit: SupplyUnitValue | string;
  unit_label: string;
  package_amount: number;
  remaining_amount: number;
  opened_at: string | null;
  balance_at: string | null;
  interval_days: number | null;
  manual_reminder_on: string | null;
  preferred_shop_id: number | null;
  dosage: SupplyDosage | null;
  forecast: SupplyForecastData;
  reorder_offers: DeliveryOfferItem[];
  archived_at: string | null;
};

export type SuppliesListMeta = {
  limit_per_tank: number;
  low_stock_lead_days: number;
};

export type SuppliesListResponse = {
  data: SupplyItem[];
  meta: SuppliesListMeta;
};

export type CreateSupplyPayload = {
  tank_id: number;
  catalog_id?: string | null;
  ean?: string | null;
  unit?: SupplyUnitValue | string | null;
  package_amount?: number | null;
  remaining_amount?: number | null;
  opened_at?: string | null;
  interval_days?: number | null;
  manual_reminder_on?: string | null;
  preferred_shop_id?: number | null;
};

export type UpdateSupplyPayload = {
  package_amount?: number;
  remaining_amount?: number;
  opened_at?: string;
  interval_days?: number | null;
  manual_reminder_on?: string | null;
  preferred_shop_id?: number | null;
};

export type ArchiveSupplyResponse = {
  id: number;
  archived: boolean;
  archived_at: string | null;
};

export type CreateSupplyEventPayload = {
  kind: SupplyEventKindValue;
  idempotency_key: string;
  occurred_at: string;
  source?: SupplyEventSourceValue;
  device_sensor_id?: string | null;
};

export type SupplyEventRecord = {
  id: number;
  supply_id: number;
  kind: SupplyEventKindValue | string;
  occurred_at: string | null;
  delta_amount: number;
  source: string;
  device_sensor_id: string | null;
  idempotency_key: string | null;
};

export type RecordSupplyEventResponse = {
  event: SupplyEventRecord;
  supply: SupplyItem;
};

export type KnowledgeBundleVariant = 'basic' | 'full';

export type KnowledgeBundleManifest = {
  version: string;
  variant: KnowledgeBundleVariant;
  batch_id: number | null;
  size_bytes: number;
  sha256: string;
  generated_at: string;
  url: string;
};

export type KnowledgeBundleSpec = {
  ean: string | null;
  source_kind: string;
  source_kind_label: string;
  source_ref: string | null;
  evidence_quote: string;
  attributes: Record<string, unknown>;
  verified_at: string | null;
};

export type KnowledgeBundleDiscrepancy = {
  column: string;
  band_range: string;
  excerpt: string;
};

export type KnowledgeBundleFaunaItem = {
  id: string;
  name: string;
  latin: string | null;
  kind: string | null;
  size: number | null;
  temp: number | null;
  ph: number[];
  tank_sizes: number[];
  tank_types: number[];
  temperament: number | null;
  zone: number | null;
  any_size: boolean;
  any_type: boolean;
  unknown_ph: boolean;
  thumb: string | null;
  spec: KnowledgeBundleSpec | null;
  discrepancies?: KnowledgeBundleDiscrepancy[];
  description?: string | null;
};

export type KnowledgeBundleFloraItem = {
  id: string;
  name: string;
  latin: string | null;
  co2: number | null;
  tank_sizes: number[];
  tank_types: number[];
  any_size: boolean;
  any_type: boolean;
  difficulty: string | null;
  plant_zone: string | null;
  plant_size: string | null;
  thumb: string | null;
  spec: KnowledgeBundleSpec | null;
  description?: string | null;
};

export type KnowledgeBundleEquipmentItem = {
  id: string;
  name: string;
  category: string | null;
  kind: string | null;
  producer: string | null;
  brand: string | null;
  level: string | null;
  tank_sizes: number[];
  tank_types: number[];
  any_size: boolean;
  any_type: boolean;
  thumb: string | null;
  spec: KnowledgeBundleSpec | null;
  description?: string | null;
};

export type KnowledgeBundleCareItem = {
  id: string;
  name: string;
  producer: string | null;
  brand: string | null;
  task_category: string | null;
  task_kind: string | null;
  domain: string | null;
  thumb: string | null;
  spec: KnowledgeBundleSpec | null;
  description?: string | null;
};

export type KnowledgeBundleDictBand = {
  code: string;
  index: number;
  label: string;
  volume?: string;
  range_label?: string;
};

export type KnowledgeBundleDicts = {
  tank_bands: KnowledgeBundleDictBand[];
  fish_bands: string[];
  temp_bands: KnowledgeBundleDictBand[];
  ph_bands: KnowledgeBundleDictBand[];
  temperaments: string[];
  zones: string[];
  co2_needs: string[];
  tank_types: string[];
};

export type KnowledgeBundleRules = {
  fit_thresholds: number[];
  search_min_chars: number;
  compat_severity: Record<string, string>;
  compat_checks: string[];
};

export type KnowledgeBundleSynonymTarget = {
  area: string;
  id: string;
  name: string;
};

export type KnowledgeBundlePayload = {
  version: string;
  sha256: string;
  generated_at: string;
  variant: KnowledgeBundleVariant;
  batch_id: number | null;
  dicts: KnowledgeBundleDicts;
  rules: KnowledgeBundleRules;
  fauna: KnowledgeBundleFaunaItem[];
  flora: KnowledgeBundleFloraItem[];
  equipment: KnowledgeBundleEquipmentItem[];
  care: KnowledgeBundleCareItem[];
  synonyms: Record<string, KnowledgeBundleSynonymTarget[]>;
};

export type KnowledgeBundleDownloadResult =
  | { status: 'not_modified' }
  | { status: 'downloaded'; bundle: KnowledgeBundlePayload };

export type CatalogAreaValue = 'fauna' | 'flora' | 'equipment' | 'care' | 'decorations';

export type CatalogSearchHitItem = {
  area: CatalogAreaValue | string;
  id: string;
  name: string;
  latin_name: string | null;
  thumbnail_url: string | null;
  matched_by_offer_ean: boolean;
  matched_by_spec_ean: boolean;
  offers_count: number;
  min_price_grosze: number | null;
};

export type CatalogSearchMeta = {
  query: string;
  is_barcode: boolean;
  too_short: boolean;
  min_chars: number;
  total: number;
  limit: number;
};

export type CatalogSearchResponse = {
  data: CatalogSearchHitItem[];
  meta: CatalogSearchMeta;
};

export type CatalogPhotoItem = {
  id: number | null;
  url: string;
  author: string | null;
  licence: string | null;
  is_test: boolean;
  is_shop: boolean;
  shop_name: string | null;
};

export type CatalogRecordDetail = {
  area: CatalogAreaValue | string;
  id: string;
  name: string;
  latin_name: string | null;
  batch_id: number | null;
  description: string | null;
  parameters: Record<string, string>;
  photo: CatalogPhotoItem | null;
  photos: CatalogPhotoItem[];
  structured_spec: KnowledgeBundleSpec | null;
  evidence: EvidenceItem[];
  offers_count: number;
};

export type AdvisorStockLineInput =
  | string
  | {
      area?: 'fauna' | 'flora';
      id: string;
      quantity?: number;
    };

export type AdvisorCheckPayload = {
  tank_id?: number | null;
  species?: AdvisorStockLineInput[];
  items?: AdvisorStockLineInput[];
  size_band?: TankSizeBand | null;
  volume_liters?: number | null;
  tank_type?: string | null;
  temp_band?: 'cold' | 'temperate' | 'warm' | null;
  ph_band?: 'acidic' | 'neutral' | 'alkaline' | null;
  co2_dosing?: boolean;
  candidate?: {
    area: 'fauna' | 'flora';
    id: string;
    quantity?: number;
  } | null;
};

export type AdvisorFindingSeverity = 'conflict' | 'warning' | 'info';

export type AdvisorFindingItem = {
  key: string;
  check: string;
  severity: AdvisorFindingSeverity | string;
  ids: string[];
  text: string;
  evidence: EvidenceItem[];
};

export type AdvisorCheckRowItem = {
  check: string;
  checked: number;
  no_data: number;
};

export type AdvisorCheckReport = {
  assessed: boolean;
  verdict: string;
  verdict_label: string;
  unknown_count: number;
  counts: {
    conflict: number;
    warning: number;
    info: number;
  };
  findings: AdvisorFindingItem[];
  rows: AdvisorCheckRowItem[];
};

export type CalculatorName = 'volume' | 'stocking' | 'dosage' | 'co2' | 'redfield';

export type CalculatorResponseData = {
  calculator: CalculatorName | string;
  formula_name: string;
  status: 'ok' | 'brak danych' | string;
  value: number | null;
  unit: string;
  steps: string[];
  notes: string[];
  details?: Record<string, unknown>;
  molar_ratio?: number;
  mass_ratio?: number;
  zone?: string;
  zone_label?: string;
  signal?: string;
  message?: string;
};

export type AssistantIntent =
  | 'dobor_obsady'
  | 'sprawdz_zgodnosc'
  | 'pomiar'
  | 'zapas'
  | 'przypomnienie'
  | 'kalkulator'
  | 'szukaj_produktu'
  | 'poza_zakresem'
  | 'unknown';

export type AssistantMatchedRecord = {
  area: string;
  id: string;
  name: string;
  mention: string;
  confidence: number;
};

export type AssistantAmbiguity = {
  field: string;
  code: string;
  message: string;
  options?: string[];
};

export type AssistantParseData = {
  intent: AssistantIntent | string;
  query: Record<string, unknown>;
  matched_records: AssistantMatchedRecord[];
  ambiguities: AssistantAmbiguity[];
  notice: string | null;
};

export type PlanStateValue = 'draft' | 'converted';

export type PlanTempBand = 'cold' | 'temperate' | 'warm';

export type PlanPhBand = 'acidic' | 'neutral' | 'alkaline';

export type PlanSummary = {
  id: number;
  name: string;
  type: TankTypeValue | string;
  size_band: TankSizeBand | string;
  size_band_label: string;
  liters: number | null;
  temp_band: PlanTempBand | string | null;
  ph_band: PlanPhBand | string | null;
  state: PlanStateValue | string;
  converted_tank_id: number | null;
  items_count: number;
  created_at: string | null;
  updated_at: string | null;
};

export type PlansListMeta = {
  draft_count: number;
  plan_limit: number | null;
  can_create: boolean;
};

export type PlansListResponse = {
  data: PlanSummary[];
  meta: PlansListMeta;
};

export type PlanItemLine = {
  area: 'fauna' | 'flora' | string;
  catalog_id: string;
  name: string | null;
  quantity: number;
};

export type PlanEquipmentItem = {
  area: string;
  catalog_id: string;
  name: string;
  category: string | null;
};

export type PlanDetail = PlanSummary & {
  revision: string;
  items: PlanItemLine[];
  compatibility: AdvisorCheckReport;
  equipment_categories: string[];
  selected_category: string | null;
  equipment: PlanEquipmentItem[];
};

export type CreatePlanPayload = {
  name: string;
  type: TankTypeValue | string;
  liters?: number | null;
  size_band?: TankSizeBand | string | null;
  temp_band?: PlanTempBand | null;
  ph_band?: PlanPhBand | null;
};

export type UpdatePlanPayload = Partial<CreatePlanPayload> & {
  revision?: string;
};

export type PlanItemChangePayload = {
  area: 'fauna' | 'flora';
  catalog_id: string;
  quantity: number;
};

export type SimulatePlanPayload = {
  changes?: PlanItemChangePayload[];
  items?: PlanItemChangePayload[];
  type?: TankTypeValue | string | null;
  size_band?: TankSizeBand | null;
  liters?: number | null;
  temp_band?: PlanTempBand | null;
  ph_band?: PlanPhBand | null;
  co2_dosing?: boolean | null;
};

export type PlanSimulationContext = {
  type: string;
  size_band: string;
  size_band_label: string;
  liters: number | null;
  temp_band: string | null;
  ph_band: string | null;
  co2_dosing: boolean;
};

export type PlanSimulationReport = {
  plan_id: number;
  persisted: boolean;
  context: PlanSimulationContext;
  simulated_items: PlanItemLine[];
  baseline: AdvisorCheckReport;
  simulated: AdvisorCheckReport;
  diff: {
    added_findings: AdvisorFindingItem[];
    resolved_findings: AdvisorFindingItem[];
  };
};

export type PlanShoppingLine = {
  area: string;
  catalog_id: string;
  name: string;
  wanted_qty: number;
  offer_id: number;
  shop_id: number;
  location_id: number;
  variant: string;
  free_qty: number;
  price_grosze: number;
  in_stock: boolean;
  delivery_from_label: string | null;
};

export type PlanShoppingGroup = {
  shop_name: string;
  location_name: string;
  location_address: string;
  location_city: string;
  lines: PlanShoppingLine[];
};

export type PlanShoppingMissingItem = {
  area: string;
  catalog_id: string;
  name: string;
  wanted_qty: number;
};

export type PlanShoppingListData = {
  city: string | null;
  groups: PlanShoppingGroup[];
  missing: PlanShoppingMissingItem[];
};

export type ConvertPlanResponse = {
  plan_id: number;
  tank: TankDetail;
};

export type CartLineItem = {
  offer_id: number;
  shop_id: number;
  shop_name: string;
  location_id: number;
  location_name: string;
  location_address: string;
  area: string;
  legacy_id: string;
  name: string;
  variant: string;
  qty: number;
  price_grosze: number;
  price_seen_grosze: number;
  price_changed: boolean;
  regular_price_grosze: number | null;
  line_total_grosze: number;
  free_qty: number;
  in_stock: boolean;
  shippable: boolean;
  issue: string | null;
};

export type SellerProfileItem = {
  shop_id: number;
  name: string;
  slug: string;
  nip: string;
  address: string | null;
  contact_email: string | null;
  contact_phone: string | null;
  return_policy: string | null;
  is_business: boolean;
};

export type CartShippingOption = {
  id: number;
  name: string;
  fee_grosze: number;
  free_from_grosze: number | null;
  effective_fee_grosze: number;
};

export type CartDeliveryLocality = {
  id: number;
  name: string;
  label: string;
  distance_km: number | null;
};

export type CartDeliveryThreshold = {
  offers_delivery: boolean;
  subtotal_grosze: number;
  free_from_grosze: number | null;
  missing_grosze: number | null;
  free_reached: boolean;
  progress_percent: number | null;
  threshold_source: string | null;
  threshold_label: string | null;
};

export type CartUpsellSuggestion = {
  offer_id: number;
  shop_id: number;
  shop_name: string;
  area: string;
  legacy_id: string;
  name: string;
  variant: string;
  price_grosze: number;
  regular_price_grosze: number | null;
  free_qty: number;
  in_stock: boolean;
  delivery_from_label: string | null;
  thumbnail_url: string | null;
};

export type CartShopGroup = {
  shop_id: number;
  shop_name: string;
  location_id: number;
  location_name: string;
  location_address: string;
  location_city: string;
  seller: SellerProfileItem | null;
  mode: 'in_stock' | 'to_confirm' | 'mixed' | string;
  in_stock: boolean;
  mixed: boolean;
  can_online: boolean;
  can_at_pickup: boolean;
  default_payment_mode: 'online' | 'at_pickup' | string;
  items_subtotal_grosze: number;
  delivery: {
    offers_delivery: boolean;
    radius_km: number | null;
    fee_grosze: number;
    free_from_grosze: number | null;
    effective_fee_grosze: number;
    localities?: CartDeliveryLocality[];
  };
  shipping: {
    offers_shipping: boolean;
    location_has_shipping: boolean;
    all_shippable: boolean;
    non_shippable_items: string[];
    options: CartShippingOption[];
  };
  free_delivery_threshold: CartDeliveryThreshold | null;
  upsell: {
    enabled: boolean;
    suggestions: CartUpsellSuggestion[];
  };
  items: CartLineItem[];
};

export type CartData = {
  items_count: number;
  total_grosze: number;
  blocked: boolean;
  price_changed: boolean;
  price_change_message: string | null;
  needs_living_notice: boolean;
  withdrawal_notice: {
    version: string;
    text: string;
    areas: string[];
  };
  groups: CartShopGroup[];
};

export type CartDeliveryAddressInput = {
  locality_id: number;
  street: string;
  postal_code: string;
};

export type CartShippingAddressInput = {
  recipient_name: string;
  street: string;
  postal_code: string;
  city: string;
  phone: string;
};

export type SubmitCartPayload = {
  phone: string;
  living_notice?: boolean;
  invoice_requested?: boolean;
  buyer_nip?: string | null;
  company_name?: string | null;
  company_address?: string | null;
  payment_modes?: Record<string, 'online' | 'at_pickup'>;
  fulfilment_methods?: Record<string, string>;
  shipping_method_ids?: Record<string, number>;
  delivery_addresses?: Record<string, CartDeliveryAddressInput>;
  shipping_addresses?: Record<string, CartShippingAddressInput>;
};

export type OrderSummary = {
  id: number;
  public_id: string;
  shop_id: number;
  shop_name: string;
  location_id: number;
  location_name: string | null;
  location_city: string | null;
  state: string;
  state_label: string;
  payment_mode: string;
  payment_mode_label: string;
  fulfilment_mode: string;
  fulfilment_mode_label: string;
  fulfilment_method: string;
  fulfilment_method_label: string;
  total_grosze: number;
  delivery_fee_grosze: number;
  shipping_fee_grosze: number;
  paid_grosze: number;
  refunded_grosze: number;
  ean13: string | null;
  pickup_code: string | null;
  can_close: boolean;
  created_at: string | null;
  decided_at: string | null;
  pickup_due_at: string | null;
  finished_at: string | null;
};

export type SubmitCartPayment = {
  intent_id: number;
  status: string;
  amount_grosze: number;
  redirect_url: string | null;
};

export type SubmitCartResponse = {
  idempotent_replay: boolean;
  orders: OrderSummary[];
  payment: SubmitCartPayment | null;
};

export type OrderItemRow = {
  id: number;
  offer_id: number;
  area: string;
  legacy_id: string;
  name: string;
  variant: string;
  price_grosze: number;
  regular_price_grosze: number | null;
  qty: number;
  qty_confirmed: number | null;
  refunded_qty: number;
  line_total_grosze: number;
};

export type OrderEventRow = {
  from_state: string | null;
  to_state: string;
  to_state_label: string;
  occurred_at: string | null;
};

export type OrderReviewItem = {
  id: number;
  shop_id: number;
  order_id: number | null;
  rating: number;
  comment: string | null;
  created_at: string | null;
};

export type OrderDetail = OrderSummary & {
  note: string | null;
  rejection_code: string | null;
  rejection_label: string | null;
  adjustment_reason: string | null;
  decision_due_at: string | null;
  customer_due_at: string | null;
  payment_due_at: string | null;
  shipping_method_name: string | null;
  shipping_carrier: string | null;
  tracking_number: string | null;
  shipped_at: string | null;
  pickup: {
    ean13: string | null;
    pickup_code: string | null;
    pickup_due_at: string | null;
    requires_pickup_code: boolean;
  };
  seller: {
    name: string;
    nip: string;
    address: string | null;
    contact_email: string | null;
    contact_phone: string | null;
    return_policy: string | null;
  };
  location: {
    id: number;
    name: string;
    address: string;
    city: string;
    opening_hours: string | null;
  } | null;
  delivery_address: {
    formatted: string;
    distance_km: number | null;
  } | null;
  shipping_address: {
    recipient_name: string | null;
    formatted: string;
    phone: string | null;
  } | null;
  invoice: {
    buyer_nip: string;
    company_name: string;
    address: string;
  } | null;
  items: OrderItemRow[];
  events: OrderEventRow[];
  can_accept_adjustment: boolean;
  can_reorder: boolean;
  can_review: boolean;
  review_block_reason: string | null;
  review: OrderReviewItem | null;
};

export type ReorderOrderResult = {
  added_count: number;
  added: unknown[];
  price_changes: unknown[];
  unavailable: unknown[];
  issues: string[];
};

export type WatchItem = {
  id: number;
  area: CatalogAreaValue | string;
  legacy_id: string;
  name: string | null;
  status: 'pending' | 'notified' | string;
  created_at: string | null;
  notified_at: string | null;
};

export type WatchesListMeta = {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  pending_count: number;
  limit: number;
  can_add: boolean;
};

export type WatchesListResponse = {
  data: WatchItem[];
  meta: WatchesListMeta;
};

export type PrivacyExportData = Record<string, unknown>;

export type ReminderTypeValue =
  | 'water_change'
  | 'filter_cleaning'
  | 'fertilization'
  | 'water_test'
  | 'other';

export type ReminderOccurrenceState = 'pending' | 'done' | string;

export type ReminderOccurrenceItem = {
  id: number;
  reminder_id: number;
  tank_id: number;
  type: ReminderTypeValue | string;
  label: string | null;
  title: string;
  due_on: string;
  interval_days: number | null;
  state: ReminderOccurrenceState;
  completed_at: string | null;
  version: number;
  read_only: boolean;
  read_only_message: string | null;
};

export type RemindersListMeta = {
  active_count: number;
  reminder_limit: number | null;
  can_add?: boolean;
  tank_read_only?: boolean;
  from: string | null;
  to: string | null;
};

export type RemindersListResponse = {
  data: ReminderOccurrenceItem[];
  meta: RemindersListMeta;
};

export type ReminderItem = {
  id: number;
  tank_id: number;
  type: ReminderTypeValue | string;
  label: string | null;
  title: string;
  due_on: string;
  occurrence_id: number | null;
  interval_days: number | null;
  state: string;
  version: number;
  read_only: boolean;
  read_only_message: string | null;
};

export type CreateReminderPayload = {
  tank_id: number;
  type: ReminderTypeValue | string;
  label?: string | null;
  due_on: string;
  interval_days?: number | null;
};

export type UpdateReminderPayload = {
  type?: ReminderTypeValue | string;
  label?: string | null;
  due_on?: string;
  interval_days?: number | null;
  version?: number;
};

export type CompleteReminderResponse = {
  completed: boolean;
  idempotent_replay: boolean;
  occurrence: ReminderOccurrenceItem;
  next_occurrence: ReminderOccurrenceItem | null;
};

export type ReminderSuggestionSource = {
  name: string;
  evidence: EvidenceItem;
};

export type ReminderSuggestionItem = {
  type: ReminderTypeValue | string;
  label: string;
  sources: ReminderSuggestionSource[];
};

export type JournalEntryItem = {
  id: number;
  tank_id: number;
  entry_date: string;
  content: string;
  created_at: string | null;
  updated_at: string | null;
};

export type JournalListMeta = {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
  read_only: boolean;
  can_add: boolean;
  read_only_message: string | null;
};

export type JournalListResponse = {
  data: JournalEntryItem[];
  meta: JournalListMeta;
};

export type CreateJournalEntryPayload = {
  entry_date: string;
  content: string;
};

export type PushDevicePlatform = 'ios' | 'android';

export type MobilePushDeviceItem = {
  id: number;
  expo_token: string;
  platform: PushDevicePlatform | string;
  device_name: string;
  last_used_at: string | null;
  created_at: string | null;
  updated_at: string | null;
};

export type RegisterPushDevicePayload = {
  expo_token: string;
  platform: PushDevicePlatform;
  device_name: string;
};

export type NotificationCategoryItem = {
  email: boolean;
  push: boolean;
  transactional: boolean;
  decided: boolean;
  label: string;
  requires_marketing_consent?: boolean;
  marketing_consent_granted?: boolean;
};

export type NotificationPreferencesData = {
  categories: Record<string, NotificationCategoryItem>;
  quiet_hours: {
    enabled: boolean;
    start: string;
    end: string;
    timezone: string;
  };
  daily_limit: {
    limit: number;
    max_limit: number;
    default_limit: number;
  };
};

export type UpdateNotificationPreferencesPayload = {
  categories?: Record<string, { email?: boolean; push?: boolean }>;
  quiet_hours?: {
    enabled?: boolean;
    start?: string;
    end?: string;
  };
  daily_limit?: number | null;
};

export type ResponseLike = {
  ok: boolean;
  status: number;
  headers: {
    get(name: string): string | null;
  };
  text(): Promise<string>;
};

export type FetchLike = (input: string, init?: RequestInit) => Promise<ResponseLike>;

export type ApiTokenStore = {
  getToken(): Promise<string | null>;
  clearToken(): Promise<void>;
};

export type ApiClientOptions = {
  baseUrl?: string;
  fetchImpl?: FetchLike;
  tokenStore?: ApiTokenStore;
  onUnauthorized?: () => void;
  onConsentsRequired?: (requiredVersion: string | null) => void;
  onLimitReached?: (notice: LimitNotice) => void;
  onRequestSuccess?: () => void;
};

export type RequestOptions = {
  method?: 'GET' | 'POST' | 'PATCH' | 'DELETE';
  body?: unknown;
  authenticated?: boolean;
  skipUnauthorizedHandler?: boolean;
  skipSuccessHandler?: boolean;
  skipLimitHandler?: boolean;
  unwrapData?: boolean;
  treat304AsNull?: boolean;
  headers?: Record<string, string>;
};

type ApiErrorEnvelope = {
  error?: {
    code?: unknown;
    message?: unknown;
    details?: unknown;
  };
};

export class ApiRequestError extends Error {
  readonly status: number;
  readonly code: string;
  readonly retryAfterSeconds: number | null;
  readonly details: Record<string, unknown> | null;
  readonly fieldErrors: Record<string, string[]>;

  constructor(
    status: number,
    code: string,
    message: string,
    extra?: {
      retryAfterSeconds?: number | null;
      details?: Record<string, unknown> | null;
      fieldErrors?: Record<string, string[]>;
    }
  ) {
    super(message);
    this.name = 'ApiRequestError';
    this.status = status;
    this.code = code;
    this.retryAfterSeconds = extra?.retryAfterSeconds ?? null;
    this.details = extra?.details ?? null;
    this.fieldErrors = extra?.fieldErrors ?? {};
  }
}

export function getApiBaseUrl(): string {
  const configured = process.env.EXPO_PUBLIC_API_URL;
  if (typeof configured === 'string' && configured.trim() !== '') {
    return configured.trim().replace(/\/+$/, '');
  }
  return DEFAULT_API_URL;
}

export function isApiUrlAllowed(url: string, isDev: boolean): boolean {
  return isDev || process.env.EXPO_PUBLIC_TEST_HTTP === '1' || /^https:\/\//i.test(url.trim());
}

export function getServicePageUrl(slug: 'regulamin' | 'prywatnosc'): string {
  return `${getApiBaseUrl()}/${slug}`;
}

export function getOfferWebUrl(offerUrl: string): string {
  const trimmed = offerUrl.trim();
  if (/^https?:\/\//i.test(trimmed)) {
    return trimmed;
  }
  const path = trimmed.startsWith('/') ? trimmed : `/${trimmed}`;
  return `${getApiBaseUrl()}${path}`;
}

export function parseRetryAfterSeconds(raw: string | null): number | null {
  if (!raw || raw.trim() === '') {
    return null;
  }
  const trimmed = raw.trim();
  if (/^\d+$/.test(trimmed)) {
    const seconds = Number.parseInt(trimmed, 10);
    return seconds > 0 ? seconds : null;
  }
  const timestamp = Date.parse(trimmed);
  if (Number.isNaN(timestamp)) {
    return null;
  }
  const diffSeconds = Math.ceil((timestamp - Date.now()) / 1000);
  return diffSeconds > 0 ? diffSeconds : 1;
}

function extractFieldErrors(details: Record<string, unknown> | null): Record<string, string[]> {
  if (!details) {
    return {};
  }
  const result: Record<string, string[]> = {};
  for (const [key, value] of Object.entries(details)) {
    if (Array.isArray(value)) {
      const messages = value.filter((item): item is string => typeof item === 'string' && item.trim() !== '');
      if (messages.length > 0) {
        result[key] = messages;
      }
    }
  }
  return result;
}

function parseJsonSafe(raw: string): unknown {
  if (raw.trim() === '') {
    return null;
  }
  try {
    return JSON.parse(raw);
  } catch {
    return null;
  }
}

export function createApiClient(options: ApiClientOptions = {}) {
  const fetchFn: FetchLike = options.fetchImpl ?? ((url, init) => fetch(url, init));

  async function request<T>(path: string, reqOptions: RequestOptions = {}): Promise<T> {
    const baseUrl = (options.baseUrl ?? getApiBaseUrl()).replace(/\/+$/, '');
    if (!isApiUrlAllowed(baseUrl, __DEV__)) {
      throw new ApiRequestError(0, 'insecure_api_url', 'Błąd konfiguracji: adres API musi używać HTTPS.');
    }
    const normalizedPath = path.startsWith('/') ? path : `/${path}`;
    const url = `${baseUrl}${normalizedPath}`;

    const headers: Record<string, string> = {
      Accept: 'application/json',
      ...(reqOptions.headers ?? {}),
    };

    if (reqOptions.body !== undefined) {
      headers['Content-Type'] = 'application/json';
    }

    if (reqOptions.authenticated !== false && options.tokenStore) {
      const token = await options.tokenStore.getToken();
      if (token) {
        headers.Authorization = `Bearer ${token}`;
      }
    }

    let response: ResponseLike;
    try {
      response = await fetchFn(url, {
        method: reqOptions.method ?? 'GET',
        headers,
        body: reqOptions.body !== undefined ? JSON.stringify(reqOptions.body) : undefined,
      });
    } catch {
      throw new ApiRequestError(0, 'network_error', 'Brak połączenia');
    }

    if (response.status === 304 && reqOptions.treat304AsNull) {
      if (!reqOptions.skipSuccessHandler) {
        options.onRequestSuccess?.();
      }
      return null as T;
    }

    const rawText = await response.text();
    const parsed = parseJsonSafe(rawText);

    if (response.ok) {
      if (!reqOptions.skipSuccessHandler) {
        options.onRequestSuccess?.();
      }
      if (reqOptions.unwrapData !== false && parsed && typeof parsed === 'object' && 'data' in parsed) {
        return (parsed as { data: T }).data;
      }
      return parsed as T;
    }

    const envelope = (parsed && typeof parsed === 'object' ? parsed : {}) as ApiErrorEnvelope;
    const errorObj = envelope.error;
    const code = typeof errorObj?.code === 'string' ? errorObj.code : 'unknown_error';
    const serverMessage =
      typeof errorObj?.message === 'string' && errorObj.message.trim() !== ''
        ? errorObj.message.trim()
        : null;
    const details =
      errorObj?.details && typeof errorObj.details === 'object' && !Array.isArray(errorObj.details)
        ? (errorObj.details as Record<string, unknown>)
        : null;

    if (response.status === 401) {
      if (!reqOptions.skipUnauthorizedHandler) {
        await options.tokenStore?.clearToken();
        options.onUnauthorized?.();
      }
      throw new ApiRequestError(
        401,
        code,
        serverMessage ?? 'Sesja wygasła. Zaloguj się ponownie.',
        { details }
      );
    }

    if (response.status === 429) {
      const retryHeader =
        response.headers.get('Retry-After') ?? response.headers.get('retry-after');
      const retryAfterSeconds = parseRetryAfterSeconds(retryHeader);
      const rateMessage =
        retryAfterSeconds !== null
          ? `Zbyt wiele prób. Spróbuj ponownie za ${retryAfterSeconds} s.`
          : serverMessage ?? 'Zbyt wiele prób. Spróbuj ponownie później.';

      throw new ApiRequestError(429, code === 'unknown_error' ? 'rate_limit_exceeded' : code, rateMessage, {
        retryAfterSeconds,
        details,
      });
    }

    if (response.status === 403 && code === 'consents_required') {
      const requiredVersion =
        typeof details?.required_version === 'string' ? details.required_version : null;
      options.onConsentsRequired?.(requiredVersion);
      throw new ApiRequestError(
        403,
        'consents_required',
        serverMessage ?? 'Wymagana jest akceptacja aktualnej wersji regulaminu i polityki prywatności.',
        { details }
      );
    }

    if (!reqOptions.skipLimitHandler) {
      const limitNotice = mapLimitError(response.status, code, serverMessage ?? '');
      if (limitNotice) {
        options.onLimitReached?.(limitNotice);
      }
    }

    const fieldErrors = response.status === 422 ? extractFieldErrors(details) : {};
    throw new ApiRequestError(
      response.status,
      code,
      serverMessage ?? 'Nie udało się przetworzyć żądania.',
      { details, fieldErrors }
    );
  }

  return {
    request,
    bootstrap: () => request<BootstrapData>('/api/v1/bootstrap', { authenticated: false }),
    login: (payload: LoginPayload) =>
      request<LoginResponse>('/api/v1/auth/login', {
        method: 'POST',
        body: payload,
        authenticated: false,
        skipUnauthorizedHandler: true,
      }),
    socialLogin: (payload: SocialLoginPayload) =>
      request<LoginResponse>('/api/v1/auth/social', {
        method: 'POST',
        body: payload,
        authenticated: false,
        skipUnauthorizedHandler: true,
      }),
    register: (payload: RegisterPayload) =>
      request<RegisterResponse>('/api/v1/auth/register', {
        method: 'POST',
        body: payload,
        authenticated: false,
      }),
    logout: () => request<{ logged_out: boolean }>('/api/v1/auth/logout', { method: 'POST' }),
    getMe: () => request<UserProfile>('/api/v1/me'),
    startProTrial: () => request<ProTrialResponse>('/api/v1/pro/trial', { method: 'POST' }),
    cancelProTrial: () => request<ProTrialResponse>('/api/v1/pro/trial', { method: 'DELETE' }),
    updateMe: (payload: { name?: string; city?: string | null }) =>
      request<UserProfile>('/api/v1/me', { method: 'PATCH', body: payload }),
    deleteMe: (currentPassword: string) =>
      request<{ deleted: boolean }>('/api/v1/me', {
        method: 'DELETE',
        body: { current_password: currentPassword },
      }),
    acceptConsents: (payload: ConsentsPayload) =>
      request<ConsentsResponse>('/api/v1/consents', { method: 'POST', body: payload }),
    getDevices: () => request<MobileDevice[]>('/api/v1/auth/devices'),
    revokeDevice: (id: number) =>
      request<{ revoked: boolean }>(`/api/v1/auth/devices/${id}`, { method: 'DELETE' }),
    revokeOtherDevices: () =>
      request<{ revoked_count: number }>('/api/v1/auth/devices', { method: 'DELETE' }),
    getTanks: () =>
      request<TanksListResponse>('/api/v1/tanks', {
        unwrapData: false,
      }),
    createTank: (payload: CreateTankPayload) =>
      request<TankDetail>('/api/v1/tanks', {
        method: 'POST',
        body: payload,
      }),
    getTank: (tankId: number) => request<TankDetail>(`/api/v1/tanks/${tankId}`),
    getTankMeasurements: (tankId: number, limit?: number) => {
      const query = typeof limit === 'number' ? `?limit=${encodeURIComponent(String(limit))}` : '';
      return request<MeasurementsListResponse>(`/api/v1/tanks/${tankId}/measurements${query}`, {
        unwrapData: false,
      });
    },
    saveMeasurement: (
      tankId: number,
      payload: CreateMeasurementPayload,
      extra?: { skipSuccessHandler?: boolean }
    ) =>
      request<SaveMeasurementResponse>(`/api/v1/tanks/${tankId}/measurements`, {
        method: 'POST',
        body: payload,
        headers: payload.idempotency_key
          ? { 'Idempotency-Key': payload.idempotency_key }
          : undefined,
        skipSuccessHandler: extra?.skipSuccessHandler,
      }),
    getWaterHints: (tankId: number) =>
      request<WaterHintsReport | null>(`/api/v1/tanks/${tankId}/water-hints`),
    getTrends: (tankId: number, days?: number) => {
      const query = typeof days === 'number' ? `?days=${encodeURIComponent(String(days))}` : '';
      return request<MeasurementTrendsReport>(`/api/v1/tanks/${tankId}/trends${query}`);
    },
    lookupBarcode: (
      code: string,
      params?: { tankId?: number | null; city?: string | null }
    ) => {
      const queryParts: string[] = [];
      if (typeof params?.tankId === 'number' && params.tankId > 0) {
        queryParts.push(`tank_id=${encodeURIComponent(String(params.tankId))}`);
      }
      if (typeof params?.city === 'string' && params.city.trim() !== '') {
        queryParts.push(`city=${encodeURIComponent(params.city.trim())}`);
      }
      const query = queryParts.length > 0 ? `?${queryParts.join('&')}` : '';
      return request<BarcodeLookupData>(
        `/api/v1/barcodes/${encodeURIComponent(code.trim())}${query}`
      );
    },
    getSupplies: (tankId?: number) => {
      const query =
        typeof tankId === 'number' && tankId > 0
          ? `?tank_id=${encodeURIComponent(String(tankId))}`
          : '';
      return request<SuppliesListResponse>(`/api/v1/supplies${query}`, {
        unwrapData: false,
      });
    },
    createSupply: (payload: CreateSupplyPayload) =>
      request<SupplyItem>('/api/v1/supplies', {
        method: 'POST',
        body: payload,
      }),
    updateSupply: (supplyId: number, payload: UpdateSupplyPayload) =>
      request<SupplyItem>(`/api/v1/supplies/${supplyId}`, {
        method: 'PATCH',
        body: payload,
      }),
    archiveSupply: (supplyId: number) =>
      request<ArchiveSupplyResponse>(`/api/v1/supplies/${supplyId}`, {
        method: 'DELETE',
      }),
    recordSupplyEvent: (
      supplyId: number,
      payload: CreateSupplyEventPayload,
      extra?: { skipSuccessHandler?: boolean }
    ) =>
      request<RecordSupplyEventResponse>(`/api/v1/supplies/${supplyId}/events`, {
        method: 'POST',
        body: payload,
        headers: payload.idempotency_key
          ? { 'Idempotency-Key': payload.idempotency_key }
          : undefined,
        skipSuccessHandler: extra?.skipSuccessHandler,
      }),
    getKnowledgeBundleManifest: (extra?: { authenticated?: boolean }) =>
      request<KnowledgeBundleManifest>('/api/v1/kb/bundle', {
        authenticated: extra?.authenticated ?? true,
        skipSuccessHandler: true,
        skipUnauthorizedHandler: extra?.authenticated === false,
      }),
    downloadKnowledgeBundle: async (
      version: string,
      extra?: { ifNoneMatch?: string | null; authenticated?: boolean }
    ): Promise<KnowledgeBundleDownloadResult> => {
      const headers: Record<string, string> = {};
      if (extra?.ifNoneMatch && extra.ifNoneMatch.trim() !== '') {
        const cleanTag = extra.ifNoneMatch.trim().replace(/^"+|"+$/g, '');
        headers['If-None-Match'] = `"${cleanTag}"`;
      }
      const bundle = await request<KnowledgeBundlePayload | null>(
        `/api/v1/kb/bundle/${encodeURIComponent(version.trim())}`,
        {
          authenticated: extra?.authenticated ?? true,
          unwrapData: false,
          treat304AsNull: true,
          skipSuccessHandler: true,
          skipUnauthorizedHandler: extra?.authenticated === false,
          headers,
        }
      );
      if (bundle === null) {
        return { status: 'not_modified' };
      }
      return { status: 'downloaded', bundle };
    },
    searchCatalog: (
      query: string,
      params?: { area?: CatalogAreaValue | null; city?: string | null; limit?: number }
    ) => {
      const queryParts: string[] = [`q=${encodeURIComponent(query.trim())}`];
      if (params?.area) {
        queryParts.push(`area=${encodeURIComponent(params.area)}`);
      }
      if (typeof params?.city === 'string' && params.city.trim() !== '') {
        queryParts.push(`city=${encodeURIComponent(params.city.trim())}`);
      }
      if (typeof params?.limit === 'number' && params.limit > 0) {
        queryParts.push(`limit=${encodeURIComponent(String(params.limit))}`);
      }
      return request<CatalogSearchResponse>(`/api/v1/catalog/search?${queryParts.join('&')}`, {
        unwrapData: false,
      });
    },
    getCatalogRecord: (area: string, id: string) =>
      request<CatalogRecordDetail>(
        `/api/v1/catalog/${encodeURIComponent(area.trim())}/${encodeURIComponent(id.trim())}`
      ),
    checkAdvisor: (payload: AdvisorCheckPayload) =>
      request<AdvisorCheckReport>('/api/v1/advisor/check', {
        method: 'POST',
        body: payload,
      }),
    calculate: (name: CalculatorName, payload: Record<string, unknown>) =>
      request<CalculatorResponseData>(`/api/v1/calculators/${encodeURIComponent(name)}`, {
        method: 'POST',
        body: payload,
      }),
    parseAssistant: (text: string) =>
      request<AssistantParseData>('/api/v1/assistant/parse', {
        method: 'POST',
        body: { text },
      }),
    getPlans: () =>
      request<PlansListResponse>('/api/v1/plans', {
        unwrapData: false,
      }),
    createPlan: (payload: CreatePlanPayload) =>
      request<PlanDetail>('/api/v1/plans', {
        method: 'POST',
        body: payload,
      }),
    getPlan: (planId: number, category?: string | null) => {
      const query =
        typeof category === 'string' && category.trim() !== ''
          ? `?category=${encodeURIComponent(category.trim())}`
          : '';
      return request<PlanDetail>(`/api/v1/plans/${planId}${query}`);
    },
    updatePlan: (planId: number, payload: UpdatePlanPayload) =>
      request<PlanDetail>(`/api/v1/plans/${planId}`, {
        method: 'PATCH',
        body: payload,
      }),
    deletePlan: (planId: number) =>
      request<{ deleted: boolean }>(`/api/v1/plans/${planId}`, {
        method: 'DELETE',
      }),
    changePlanItem: (planId: number, payload: PlanItemChangePayload) =>
      request<PlanDetail>(`/api/v1/plans/${planId}/items`, {
        method: 'POST',
        body: payload,
      }),
    simulatePlan: (planId: number, payload: SimulatePlanPayload) =>
      request<PlanSimulationReport>(`/api/v1/plans/${planId}/simulate`, {
        method: 'POST',
        body: payload,
      }),
    getPlanShoppingList: (planId: number) =>
      request<PlanShoppingListData>(`/api/v1/plans/${planId}/shopping-list`),
    convertPlan: (planId: number) =>
      request<ConvertPlanResponse>(`/api/v1/plans/${planId}/convert`, {
        method: 'POST',
      }),
    getCart: () => request<CartData>('/api/v1/cart'),
    addCartItem: (offerId: number, qty: number) =>
      request<CartData>('/api/v1/cart/items', {
        method: 'POST',
        body: { offer_id: offerId, qty },
      }),
    updateCartItem: (offerId: number, qty: number) =>
      request<CartData>(`/api/v1/cart/items/${offerId}`, {
        method: 'PATCH',
        body: { qty },
      }),
    removeCartItem: (offerId: number) =>
      request<CartData>(`/api/v1/cart/items/${offerId}`, {
        method: 'DELETE',
      }),
    acceptCartPrices: () =>
      request<CartData>('/api/v1/cart/accept-prices', {
        method: 'POST',
      }),
    submitCart: (payload: SubmitCartPayload, idempotencyKey: string) =>
      request<SubmitCartResponse>('/api/v1/cart/submit', {
        method: 'POST',
        body: payload,
        headers: { 'Idempotency-Key': idempotencyKey },
      }),
    getOrders: () => request<OrderSummary[]>('/api/v1/orders'),
    getOrder: (orderId: number) => request<OrderDetail>(`/api/v1/orders/${orderId}`),
    closeOrder: (orderId: number, reason?: string | null) =>
      request<OrderDetail>(`/api/v1/orders/${orderId}/close`, {
        method: 'POST',
        body: reason && reason.trim() !== '' ? { reason: reason.trim() } : {},
      }),
    acceptOrderAdjustment: (orderId: number) =>
      request<OrderDetail>(`/api/v1/orders/${orderId}/accept-adjustment`, {
        method: 'POST',
      }),
    reorderOrder: (orderId: number) =>
      request<ReorderOrderResult>(`/api/v1/orders/${orderId}/reorder`, {
        method: 'POST',
      }),
    reviewOrder: (orderId: number, payload: { rating: number; comment?: string | null }) =>
      request<OrderReviewItem>(`/api/v1/orders/${orderId}/review`, {
        method: 'POST',
        body: payload,
      }),
    getWatches: (page?: number) => {
      const query =
        typeof page === 'number' && page > 1 ? `?page=${encodeURIComponent(String(page))}` : '';
      return request<WatchesListResponse>(`/api/v1/watches${query}`, {
        unwrapData: false,
      });
    },
    addWatch: (area: string, legacyId: string) =>
      request<WatchItem>('/api/v1/watches', {
        method: 'POST',
        body: { area, legacy_id: legacyId },
      }),
    removeWatch: (watchId: number) =>
      request<{ deleted: boolean }>(`/api/v1/watches/${watchId}`, {
        method: 'DELETE',
      }),
    removeWatchByRecord: (area: string, id: string) =>
      request<{ deleted: boolean }>(
        `/api/v1/watches/${encodeURIComponent(area.trim())}/${encodeURIComponent(id.trim())}`,
        {
          method: 'DELETE',
        }
      ),
    exportPrivacyData: () =>
      request<PrivacyExportData>('/api/v1/privacy/export', {
        method: 'POST',
      }),
    getReminders: (params?: {
      tankId?: number | null;
      from?: string | null;
      to?: string | null;
      includeCompleted?: boolean;
    }) => {
      const queryParts: string[] = [];
      if (typeof params?.tankId === 'number' && params.tankId > 0) {
        queryParts.push(`tank_id=${encodeURIComponent(String(params.tankId))}`);
      }
      if (typeof params?.from === 'string' && params.from.trim() !== '') {
        queryParts.push(`from=${encodeURIComponent(params.from.trim())}`);
      }
      if (typeof params?.to === 'string' && params.to.trim() !== '') {
        queryParts.push(`to=${encodeURIComponent(params.to.trim())}`);
      }
      if (params?.includeCompleted) {
        queryParts.push('include_completed=1');
      }
      const query = queryParts.length > 0 ? `?${queryParts.join('&')}` : '';
      return request<RemindersListResponse>(`/api/v1/reminders${query}`, {
        unwrapData: false,
      });
    },
    getTankReminders: (
      tankId: number,
      params?: {
        from?: string | null;
        to?: string | null;
        includeCompleted?: boolean;
      }
    ) => {
      const queryParts: string[] = [];
      if (typeof params?.from === 'string' && params.from.trim() !== '') {
        queryParts.push(`from=${encodeURIComponent(params.from.trim())}`);
      }
      if (typeof params?.to === 'string' && params.to.trim() !== '') {
        queryParts.push(`to=${encodeURIComponent(params.to.trim())}`);
      }
      if (params?.includeCompleted) {
        queryParts.push('include_completed=1');
      }
      const query = queryParts.length > 0 ? `?${queryParts.join('&')}` : '';
      return request<RemindersListResponse>(`/api/v1/tanks/${tankId}/reminders${query}`, {
        unwrapData: false,
      });
    },
    createReminder: (payload: CreateReminderPayload) =>
      request<ReminderItem>('/api/v1/reminders', {
        method: 'POST',
        body: payload,
      }),
    updateReminder: (reminderId: number, payload: UpdateReminderPayload) =>
      request<ReminderItem>(`/api/v1/reminders/${reminderId}`, {
        method: 'PATCH',
        body: payload,
      }),
    completeReminderOccurrence: (
      occurrenceId: number,
      idempotencyKey: string,
      extra?: { skipSuccessHandler?: boolean }
    ) =>
      request<CompleteReminderResponse>(`/api/v1/reminders/occurrences/${occurrenceId}/complete`, {
        method: 'POST',
        body: { idempotency_key: idempotencyKey },
        headers: idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : undefined,
        skipSuccessHandler: extra?.skipSuccessHandler,
      }),
    completeReminder: (
      reminderId: number,
      idempotencyKey: string,
      extra?: { skipSuccessHandler?: boolean }
    ) =>
      request<CompleteReminderResponse>(`/api/v1/reminders/${reminderId}/complete`, {
        method: 'POST',
        body: { idempotency_key: idempotencyKey },
        headers: idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : undefined,
        skipSuccessHandler: extra?.skipSuccessHandler,
      }),
    deleteReminder: (reminderId: number) =>
      request<{ id: number; cancelled: boolean }>(`/api/v1/reminders/${reminderId}`, {
        method: 'DELETE',
      }),
    getReminderSuggestions: (tankId: number, extra?: { skipLimitHandler?: boolean }) =>
      request<ReminderSuggestionItem[]>(
        `/api/v1/reminders/suggestions?tank_id=${encodeURIComponent(String(tankId))}`,
        {
          skipLimitHandler: extra?.skipLimitHandler,
        }
      ),
    getTankJournal: (
      tankId: number,
      params?: { page?: number; perPage?: number },
      extra?: { skipLimitHandler?: boolean }
    ) => {
      const queryParts: string[] = [];
      if (typeof params?.page === 'number' && params.page >= 1) {
        queryParts.push(`page=${encodeURIComponent(String(params.page))}`);
      }
      if (typeof params?.perPage === 'number' && params.perPage >= 1) {
        queryParts.push(`per_page=${encodeURIComponent(String(params.perPage))}`);
      }
      const query = queryParts.length > 0 ? `?${queryParts.join('&')}` : '';
      return request<JournalListResponse>(`/api/v1/tanks/${tankId}/journal${query}`, {
        unwrapData: false,
        skipLimitHandler: extra?.skipLimitHandler,
      });
    },
    createJournalEntry: (tankId: number, payload: CreateJournalEntryPayload) =>
      request<JournalEntryItem>(`/api/v1/tanks/${tankId}/journal`, {
        method: 'POST',
        body: payload,
      }),
    deleteJournalEntry: (tankId: number, entryId: number) =>
      request<{ id: number; deleted: boolean }>(`/api/v1/tanks/${tankId}/journal/${entryId}`, {
        method: 'DELETE',
      }),
    getPushDevices: (extra?: { skipLimitHandler?: boolean }) =>
      request<MobilePushDeviceItem[]>('/api/v1/push/devices', {
        skipLimitHandler: extra?.skipLimitHandler,
      }),
    registerPushDevice: (
      payload: RegisterPushDevicePayload,
      extra?: { skipLimitHandler?: boolean; skipSuccessHandler?: boolean }
    ) =>
      request<MobilePushDeviceItem>('/api/v1/push/devices', {
        method: 'POST',
        body: payload,
        skipLimitHandler: extra?.skipLimitHandler,
        skipSuccessHandler: extra?.skipSuccessHandler,
      }),
    unregisterPushDeviceByToken: (
      expoToken?: string | null,
      extra?: { skipLimitHandler?: boolean; skipUnauthorizedHandler?: boolean; skipSuccessHandler?: boolean }
    ) =>
      request<{ deleted_count: number }>('/api/v1/push/devices', {
        method: 'DELETE',
        body: expoToken && expoToken.trim() !== '' ? { expo_token: expoToken.trim() } : {},
        skipLimitHandler: extra?.skipLimitHandler,
        skipUnauthorizedHandler: extra?.skipUnauthorizedHandler,
        skipSuccessHandler: extra?.skipSuccessHandler,
      }),
    unregisterPushDevice: (deviceId: number) =>
      request<{ id: number; deleted: boolean }>(`/api/v1/push/devices/${deviceId}`, {
        method: 'DELETE',
      }),
    getNotificationPreferences: () =>
      request<NotificationPreferencesData>('/api/v1/notification-preferences'),
    updateNotificationPreferences: (payload: UpdateNotificationPreferencesPayload) =>
      request<NotificationPreferencesData>('/api/v1/notification-preferences', {
        method: 'PATCH',
        body: payload,
      }),
  };
}

export type ApiClient = ReturnType<typeof createApiClient>;
