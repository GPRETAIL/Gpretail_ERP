import { TYPE } from "@/shared/theme/typeScale";
import useAsyncQuery from "@/shared/hooks/useAsyncQuery";
import SearchGridPanel from "@/shared/components/SearchGridPanel";
import useSearchGrid from "@/shared/hooks/useSearchGrid";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  Archive,
  CheckCircle2,
  Clock3,
  Cloud,
  Download,
  HardDrive,
  History,
  KeyRound,
  Play,
  RotateCcw,
  Save,
  Search,
  RefreshCw,
  Shield,
  Trash2,
  Upload,
} from "lucide-react";
import { toast } from "react-toastify";
import { useSelector } from "react-redux";
import { alpha } from "@mui/material/styles";
import {
  Box,
  Button,
  Checkbox,
  FormControlLabel,
  MenuItem,
  Stack,
  TextField,
  Typography,
} from "@mui/material";
import api from "@/shared/api/apiClient";
import { canSwitchStores } from "@/features/auth/utils/accessControl";
import { getRuntimeRoutingSnapshot } from "@/shared/api/runtimeRouting";
import ConfirmDialog from "@/shared/components/ConfirmDialog";
import FilterableDataTable from "@/shared/components/FilterableDataTable";
import PageSkeleton from "@/shared/components/PageSkeleton";
import { FIELD_HEIGHT, muiFieldSx } from "@/shared/theme/formControlSizes";
import InfoHint from "@/shared/components/InfoHint";

const MODULE_LABELS = { crm: "CRM", hrms: "HRMS" };

const fieldSx = muiFieldSx;
const cardSx = { borderRadius: "7px", border: "1px solid", borderColor: "divider", bgcolor: "background.paper", boxShadow: 3, p: 2 };

const storageModeOptions = [
  { value: "local", label: "Local Storage" },
  { value: "cloud", label: "Cloud Storage (OCI Object Storage)" },
  { value: "hybrid", label: "Hybrid (Local + OCI Cloud)" },
];

const backupTypeOptions = [
  { value: "full", label: "Full Backup" },
  { value: "incremental", label: "Incremental Backup" },
  { value: "module", label: "Module-wise Backup" },
];

const restoreTypeOptions = [
  { value: "partial", label: "Partial Restore" },
  { value: "full", label: "Full Restore" },
];

const scheduleFrequencyOptions = [
  { value: "daily", label: "Daily" },
  { value: "weekly", label: "Weekly" },
  { value: "monthly", label: "Monthly" },
];

const weekDayOptions = [
  { value: 0, label: "Sunday" },
  { value: 1, label: "Monday" },
  { value: 2, label: "Tuesday" },
  { value: 3, label: "Wednesday" },
  { value: 4, label: "Thursday" },
  { value: 5, label: "Friday" },
  { value: 6, label: "Saturday" },
];

const toText = (value, fallback = "--") => {
  if (value === null || value === undefined) return fallback;
  const text = String(value).trim();
  return text || fallback;
};

const toDateTime = (value) => {
  if (!value) return "--";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "--";
  return date.toLocaleString();
};

const parseJsonLike = (value) => {
  if (typeof value !== "string") return value;
  const text = value.trim();
  if (!text) return null;
  try {
    return JSON.parse(text);
  } catch {
    return value;
  }
};

const toStringArray = (value) => {
  const parsed = parseJsonLike(value);
  if (Array.isArray(parsed)) {
    return parsed
      .map((entry) => String(entry ?? "").trim())
      .filter(Boolean);
  }
  if (parsed === null || parsed === undefined) return [];
  const text = String(parsed).trim();
  return text ? [text] : [];
};

const toNumberArray = (value) => {
  const parsed = parseJsonLike(value);
  if (Array.isArray(parsed)) {
    return parsed
      .map((entry) => Number(entry))
      .filter((entry) => Number.isFinite(entry));
  }
  const numeric = Number(parsed);
  return Number.isFinite(numeric) ? [numeric] : [];
};

const toObject = (value) => {
  const parsed = parseJsonLike(value);
  return parsed && typeof parsed === "object" && !Array.isArray(parsed) ? parsed : {};
};

const createDefaultCreateForm = () => ({
  backupType: "full",
  storageMode: "local",
  moduleNames: [],
  encryptionEnabled: false,
  encryptionPassword: "",
  restorePasswordHint: "",
});

const createDefaultSettingsForm = () => ({
  storageMode: "local",
  localStorageEnabled: true,
  cloudStorageEnabled: false,
  encryptionEnabled: false,
  encryptionPassword: "",
  restorePasswordHint: "",
  scheduleEnabled: false,
  scheduleFrequency: "daily",
  scheduleTime: "02:00",
  scheduleDayOfWeek: 1,
  scheduleDayOfMonth: 1,
  scheduleBackupType: "full",
  scheduleModuleNames: [],
  retentionDaily: 7,
  retentionWeekly: 4,
  retentionMonthly: 12,
  autoCleanupEnabled: true,
  // Oracle Cloud Infrastructure (OCI) Object Storage
  ociNamespace: "",
  ociRegion: "ap-mumbai-1",
  ociAccessKeyId: "",
  ociSecretAccessKey: "",
  ociBucket: "",
});

const createDefaultRestoreForm = () => ({
  backupId: "",
  restoreType: "partial",
  moduleNames: [],
  targetCompanyId: "",
  password: "",
  selectedDate: "",
});

const normalizeSetting = (setting = {}) => ({
  storageMode: setting.storage_mode || setting.storageMode || "local",
  localStorageEnabled: setting.local_storage_enabled ?? setting.localStorageEnabled ?? true,
  cloudStorageEnabled: setting.cloud_storage_enabled ?? setting.cloudStorageEnabled ?? false,
  encryptionEnabled: setting.encryption_enabled ?? setting.encryptionEnabled ?? false,
  encryptionPassword: setting.encryption_password || setting.encryptionPassword || "",
  scheduledEncryptionConfigured: setting.scheduled_encryption_configured ?? setting.scheduledEncryptionConfigured ?? false,
  restorePasswordHint: setting.restore_password_hint || setting.restorePasswordHint || "",
  scheduleEnabled: setting.schedule_enabled ?? setting.scheduleEnabled ?? false,
  scheduleFrequency: setting.schedule_frequency || setting.scheduleFrequency || "daily",
  scheduleTime: setting.schedule_time || setting.scheduleTime || "02:00",
  scheduleDayOfWeek: setting.schedule_day_of_week ?? setting.scheduleDayOfWeek ?? 1,
  scheduleDayOfMonth: setting.schedule_day_of_month ?? setting.scheduleDayOfMonth ?? 1,
  scheduleBackupType: (setting.schedule_backup_type || setting.scheduleBackupType || "full") === "branch"
    ? "full"
    : (setting.schedule_backup_type || setting.scheduleBackupType || "full"),
  scheduleModuleNames: toStringArray(setting.schedule_module_names ?? setting.scheduleModuleNames),
  retentionDaily: setting.retention_daily ?? setting.retentionDaily ?? 7,
  retentionWeekly: setting.retention_weekly ?? setting.retentionWeekly ?? 4,
  retentionMonthly: setting.retention_monthly ?? setting.retentionMonthly ?? 12,
  autoCleanupEnabled: setting.auto_cleanup_enabled ?? setting.autoCleanupEnabled ?? true,
  nextScheduledAt: setting.next_scheduled_at || setting.nextScheduledAt || null,
  lastScheduledAt: setting.last_scheduled_at || setting.lastScheduledAt || null,
  // Oracle Cloud Infrastructure (OCI) Object Storage
  ociNamespace: setting.oci_namespace || setting.ociNamespace || "",
  ociRegion: setting.oci_region || setting.ociRegion || "ap-mumbai-1",
  ociAccessKeyId: setting.oci_access_key_id || setting.ociAccessKeyId || "",
  ociSecretAccessKey: setting.oci_secret_access_key || setting.ociSecretAccessKey || "",
  ociBucket: setting.oci_bucket || setting.ociBucket || "",
  cloudConfigured: setting.cloud_configured ?? false,
});

const normalizeBackupRow = (row = {}) => ({
  ...row,
  module_names: toStringArray(row.module_names),
  branch_company_ids: toNumberArray(row.branch_company_ids),
  summary: toObject(row.summary),
  company:
    row.company && typeof row.company === "object"
      ? row.company
      : row.company_name
        ? { id: row.company_id ?? null, name: row.company_name }
        : null,
});

const normalizeRestoreRow = (row = {}) => ({
  ...row,
  module_names: toStringArray(row.module_names),
  summary: toObject(row.summary),
});

const MultiSelectInput = ({
  label,
  value = [],
  onChange,
  options = [],
  helperText = "",
  placeholder = "Select options",
  disabled = false,
}) => {
  const [isOpen, setIsOpen] = useState(false);
  const wrapperRef = useRef(null);
  const safeValue = useMemo(() => toStringArray(value), [value]);

  useEffect(() => {
    const handleClickOutside = (event) => {
      if (!wrapperRef.current?.contains(event.target)) setIsOpen(false);
    };
    document.addEventListener("mousedown", handleClickOutside);
    return () => document.removeEventListener("mousedown", handleClickOutside);
  }, []);

  const selectedSet = new Set(safeValue.map(String));
  const selectedLabels = options
    .filter((option) => selectedSet.has(String(option.value)))
    .map((option) => option.label);

  const toggle = (optionValue) => {
    if (disabled) return;
    const normalized = String(optionValue);
    const next = selectedSet.has(normalized)
      ? safeValue.filter((entry) => String(entry) !== normalized)
      : [...safeValue, normalized];
    onChange(next);
  };

  return (
    <Stack spacing={0.5}>
      <Typography component="label" sx={{ display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>{label}</Typography>
      <Box sx={{ position: "relative" }} ref={wrapperRef}>
        <Box
          component="button"
          type="button"
          onClick={() => !disabled && setIsOpen((prev) => !prev)}
          disabled={disabled}
          sx={{
            display: "flex", minHeight: 40, width: "100%", alignItems: "center", justifyContent: "space-between",
            borderRadius: "4px", border: "1px solid", borderColor: "divider", px: 1.5, py: 1, textAlign: "left",
            fontSize: 12.25, fontFamily: "inherit", cursor: disabled ? "not-allowed" : "pointer",
            bgcolor: disabled ? "action.hover" : "background.paper", color: disabled ? "text.disabled" : "text.primary",
            "&:focus": { borderColor: "primary.main", outline: "none" },
          }}
        >
          <Box component="span" sx={{ color: selectedLabels.length ? "text.primary" : "text.disabled" }}>
            {selectedLabels.length ? selectedLabels.join(", ") : placeholder}
          </Box>
          <Box sx={{ color: "text.disabled", display: "inline-flex" }}>
            <Search size={16} />
          </Box>
        </Box>
        {isOpen ? (
          <Box
            sx={{
              position: "absolute", zIndex: 20, mt: 0.5, maxHeight: 224, width: "100%", overflow: "auto",
              borderRadius: "4px", border: "1px solid", borderColor: "divider", bgcolor: "background.paper", boxShadow: 4,
            }}
          >
            {options.map((option) => {
              const checked = selectedSet.has(String(option.value));
              return (
                <Stack
                  key={option.value}
                  component="label"
                  direction="row"
                  spacing={1}
                  sx={{
                    alignItems: "center", cursor: "pointer", borderBottom: "1px solid", borderColor: "divider",
                    px: 1.5, py: 1, fontSize: 12.25, color: "text.secondary",
                    "&:hover": { bgcolor: "action.hover" }, "&:last-of-type": { borderBottom: 0 },
                  }}
                >
                  <Checkbox checked={checked} onChange={() => toggle(option.value)} size="small" sx={{ p: 0 }} />
                  <Box component="span">{option.label}</Box>
                </Stack>
              );
            })}
          </Box>
        ) : null}
      </Box>
      {helperText ? <Typography sx={{ fontSize: TYPE.small, color: "text.secondary" }}>{helperText}</Typography> : null}
    </Stack>
  );
};

export default function BackupCenter() {
  const restoreCardRef = useRef(null);
  const authUser = useSelector((state) => state.auth.user);
  const userRole = String(authUser?.role || "").toLowerCase();
  const isSuperAdmin = userRole === "super_admin";
  const canSelectStore = canSwitchStores(authUser);
  const canManageAllStores = isSuperAdmin || (userRole === "admin" && !authUser?.store_id);
  const [backupNode] = useState(() => getRuntimeRoutingSnapshot());
  const backupTarget = backupNode.currentTarget;
  const backupBaseURL = (backupTarget === "local" ? backupNode.localBaseUrl : backupNode.cloudBaseUrl) || "/api";
  const [initialLoading, setLoading] = useState(true);
  const [selectedCompanyId, setSelectedCompanyId] = useState(() => sessionStorage.getItem("activeStoreId") || "");
  const [overview, setOverview] = useState({
    companies: [],
    moduleOptions: [],
    schedulerRunning: false,
    nightlyCopy: {},
    setting: createDefaultSettingsForm(),
    stats: {
      last_backup_status: "never",
      last_backup_at: null,
      next_scheduled_backup: null,
      storage_usage: {
        local_label: "0 B",
        cloud_label: "0 B",
        total_label: "0 B",
      },
      total_backups: 0,
      success_count: 0,
      failed_count: 0,
    },
    backups: [],
    restores: [],
    cronSecretConfigured: false,
  });
  const [createForm, setCreateForm] = useState(createDefaultCreateForm);
  const [settingsForm, setSettingsForm] = useState(createDefaultSettingsForm);
  const [restoreForm, setRestoreForm] = useState(createDefaultRestoreForm);
  const [historyFilters, setHistoryFilters] = useState({
    status: "",
    module: "",
    branchCompanyId: "",
    dateFrom: "",
    dateTo: "",
  });
  // FilterableDataTable's page-size dropdown only offers 20/60/100/150 - a
  // default outside that list still paginates correctly (safeLimit isn't
  // clamped to the list), but the dropdown shows nothing selected. Match it.
  const [restoreCardHighlighted, setRestoreCardHighlighted] = useState(false);
  const [deleteDialog, setDeleteDialog] = useState({ open: false, row: null });
  const [importFile, setImportFile] = useState(null);
  const [importPassword, setImportPassword] = useState("");
  const importFileInputRef = useRef(null);
  const [creatingBackup, setCreatingBackup] = useState(false);
  const [createElapsedMs, setCreateElapsedMs] = useState(0);
  const [restoring, setRestoring] = useState(false);
  const [importing, setImporting] = useState(false);
  // The server's question when records were saved after the backup. The text stays while the dialog closes.
  const [restoreQuestion, setRestoreQuestion] = useState({ open: false, message: "", proceed: null });
  const [savingSettings, setSavingSettings] = useState(false);
  const operationPending = useRef(false);
  const [restoreElapsedMs, setRestoreElapsedMs] = useState(0);

  useEffect(() => {
    if (!creatingBackup) return undefined;
    const start = Date.now();
    const interval = setInterval(() => setCreateElapsedMs(Date.now() - start), 200);
    return () => clearInterval(interval);
  }, [creatingBackup]);

  useEffect(() => {
    if (!restoring) return undefined;
    const start = Date.now();
    const interval = setInterval(() => setRestoreElapsedMs(Date.now() - start), 200);
    return () => clearInterval(interval);
  }, [restoring]);

  const formatElapsed = (ms) => `${(ms / 1000).toFixed(1)}s`;

  const fetchOverview = useCallback(async ({ signal }) => {
    const response = await api.get("/backups/overview", { signal, __backupTarget: backupTarget, __backupBaseURL: backupBaseURL, storeScopeId: selectedCompanyId, params: selectedCompanyId ? { companyId: selectedCompanyId } : {} });
    return response.data?.data || {};
  }, [selectedCompanyId, backupTarget, backupBaseURL]);
  const { loading: overviewLoading, reload: refreshOverview } = useAsyncQuery(fetchOverview, {
    onSuccess: data => {
      const normalizedSetting = normalizeSetting(data.setting || {});
      setOverview({
        companies: Array.isArray(data.companies)
          ? data.companies.filter((company) => company && typeof company === "object")
          : [],
        moduleOptions: toStringArray(data.moduleOptions),
        schedulerRunning: !!data.schedulerRunning,
        nightlyCopy: data.nightlyCopy || {},
        setting: normalizedSetting,
        stats: data.stats || {},
        backups: Array.isArray(data.backups) ? data.backups.map(normalizeBackupRow) : [],
        restores: Array.isArray(data.restores) ? data.restores.map(normalizeRestoreRow) : [],
        cronSecretConfigured: !!data.cronSecretConfigured,
      });
      setSettingsForm(normalizedSetting);
      setCreateForm((prev) => ({
        ...prev,
        storageMode: normalizedSetting.storageMode || prev.storageMode,
        encryptionEnabled: !!normalizedSetting.encryptionEnabled,
        restorePasswordHint: normalizedSetting.restorePasswordHint || "",
      }));
      if (!selectedCompanyId && data.companies?.length === 1) {
        setSelectedCompanyId(String(data.companies[0].id));
      }
      setLoading(false);
    },
    onError: err => { setLoading(false); toast.error(err.response?.data?.message || "Failed to load backup center"); },
  });
  const loading = initialLoading || overviewLoading;
  const loadOverview = async () => { refreshOverview(); };

  const companyOptions = useMemo(
    () => (overview.companies || []).map((company) => ({ value: String(company.id), label: company.name })),
    [overview.companies]
  );

  const moduleOptions = useMemo(
    () => (overview.moduleOptions || []).map((name) => ({ value: name, label: MODULE_LABELS[name] || name.replace(/\b\w/g, (char) => char.toUpperCase()) })),
    [overview.moduleOptions]
  );

  const companyNameById = useMemo(
    () => Object.fromEntries((overview.companies || []).map((company) => [String(company.id), company.name])),
    [overview.companies]
  );

  const currentStoreLabel = useMemo(() => {
    if (selectedCompanyId) return companyNameById[String(selectedCompanyId)] || `Store ${selectedCompanyId}`;
    if (authUser?.company_id) return companyNameById[String(authUser.company_id)] || authUser?.company_name || `Store ${authUser.company_id}`;
    return companyOptions[0]?.label || "Current Store";
  }, [authUser, companyNameById, companyOptions, selectedCompanyId]);

  const selectedScopeLabel = useMemo(() => {
    if (canSelectStore) {
      return selectedCompanyId
        ? companyNameById[String(selectedCompanyId)] || `Store ${selectedCompanyId}`
        : "All Stores";
    }
    return currentStoreLabel;
  }, [companyNameById, currentStoreLabel, canSelectStore, selectedCompanyId]);

  const selectedBackupRecord = useMemo(
    () => (overview.backups || []).find((row) => String(row.id) === String(restoreForm.backupId)) || null,
    [overview.backups, restoreForm.backupId]
  );

  const restoreModuleLocked = selectedBackupRecord?.backup_type === "module";

  if (createForm.backupType !== "module" && createForm.moduleNames.length) {
    setCreateForm(previous => ({ ...previous, moduleNames: [] }));
  }
  if (settingsForm.scheduleBackupType !== "module" && settingsForm.scheduleModuleNames.length) {
    setSettingsForm(previous => ({ ...previous, scheduleModuleNames: [] }));
  }
  if (restoreModuleLocked) {
    const selectedModules = selectedBackupRecord.module_names || [];
    if (restoreForm.moduleNames.length !== selectedModules.length || restoreForm.moduleNames.some((entry, index) => entry !== selectedModules[index])) {
      setRestoreForm(previous => ({ ...previous, moduleNames: selectedModules }));
    }
  }

  const filteredBackups = useMemo(() => {
    return (overview.backups || []).filter((row) => {
      if (historyFilters.status && row.status !== historyFilters.status) return false;
      if (historyFilters.module && !row.module_names?.includes(historyFilters.module)) return false;
      if (historyFilters.branchCompanyId) {
        const branchId = Number(historyFilters.branchCompanyId);
        if (!row.branch_company_ids?.includes(branchId) && Number(row.company_id) !== branchId) return false;
      }
      if (historyFilters.dateFrom) {
        const createdAt = new Date(row.created_at || row.completed_at || row.started_at || 0);
        if (createdAt < new Date(historyFilters.dateFrom)) return false;
      }
      if (historyFilters.dateTo) {
        const createdAt = new Date(row.created_at || row.completed_at || row.started_at || 0);
        const maxDate = new Date(historyFilters.dateTo);
        maxDate.setHours(23, 59, 59, 999);
        if (createdAt > maxDate) return false;
      }
      return true;
    });
  }, [overview.backups, historyFilters]);

  const backupGrid = useSearchGrid({ sourceRows: filteredBackups, paginationMode: "client", scopeKey: JSON.stringify([selectedCompanyId, historyFilters]) });
  const restoreGrid = useSearchGrid({ sourceRows: overview.restores || [], paginationMode: "client", scopeKey: selectedCompanyId });
  const { page: backupHistoryPage, setPage: setBackupHistoryPage, limit: backupHistoryLimit, setLimit: setBackupHistoryLimit } = backupGrid;
  const { page: restoreHistoryPage, setPage: setRestoreHistoryPage, limit: restoreHistoryLimit, setLimit: setRestoreHistoryLimit } = restoreGrid;

  const backupColumns = [
    {
      key: "file_name",
      label: "Backup",
      render: (_, row) => row.file_name || `Backup #${row.id}`,
      searchValue: (row) => `${row.file_name || ""} ${row.backup_type} ${row.status} ${row.storage_mode}`,
    },
    { key: "backup_type", label: "Type", render: (value) => toText(value).replace(/\b\w/g, (char) => char.toUpperCase()) },
    { key: "status", label: "Status", render: (value) => toText(value).replace(/\b\w/g, (char) => char.toUpperCase()) },
    { key: "storage_mode", label: "Storage", render: (value) => toText(value).replace(/\b\w/g, (char) => char.toUpperCase()) },
    {
      key: "scope",
      label: "Scope",
      render: (_, row) => {
        const storeLabel = row.company?.name
          || (row.branch_company_ids?.length === 1 ? companyNameById[String(row.branch_company_ids[0])] || `Store ${row.branch_company_ids[0]}` : "");
        if (row.module_names?.length && storeLabel) return `${row.module_names.join(", ")} / ${storeLabel}`;
        if (row.module_names?.length) return row.module_names.join(", ");
        if (storeLabel) return storeLabel;
        return "All Stores";
      },
      searchValue: (row) => `${(row.module_names || []).join(" ")} ${(row.branch_company_ids || []).join(" ")}`,
    },
    { key: "file_size_label", label: "Size" },
    {
      key: "completed_at",
      label: "Completed",
      render: (value, row) => toDateTime(value || row.created_at),
    },
  ];

  const restoreColumns = [
    { key: "id", label: "Restore #" },
    { key: "restore_type", label: "Type", render: (value) => toText(value).replace(/\b\w/g, (char) => char.toUpperCase()) },
    { key: "status", label: "Status", render: (value) => toText(value).replace(/\b\w/g, (char) => char.toUpperCase()) },
    {
      key: "summary",
      label: "Summary",
      render: (_, row) => `${row.summary?.restoredRows || 0} rows`,
      searchValue: (row) => JSON.stringify(row.summary || {}),
    },
    { key: "target_company_id", label: "Target Store", render: (value) => companyNameById[String(value)] || value || "--" },
    { key: "completed_at", label: "Completed", render: (value, row) => toDateTime(value || row.created_at) },
  ];

  const createFormIncludesUsers = createForm.backupType !== "module" || createForm.moduleNames.includes("store");

  const handleCreateBackup = async () => {
    if (operationPending.current) return;
    if (!selectedCompanyId && overview.companies.length > 1) { toast.warning("Select one store before creating an archive."); return; }
    if (createForm.backupType === "module" && !createForm.moduleNames.length) {
      toast.warning("Select at least one module for module-wise backup");
      return;
    }
    if (createFormIncludesUsers && !createForm.encryptionEnabled) {
      toast.warning('This backup includes the Users table (login accounts) - enable encryption first, or pick a module-wise backup that excludes "Store".');
      return;
    }
    if (createForm.encryptionEnabled && !createForm.encryptionPassword) {
      toast.warning("Enter an encryption password before running an encrypted backup.");
      return;
    }
    setCreateElapsedMs(0);
    operationPending.current = true;
    setCreatingBackup(true);
    try {
      const response = await api.post("/backups", {
        ...createForm,
        companyId: selectedCompanyId || undefined,
      }, { __backupTarget: backupTarget, __backupBaseURL: backupBaseURL, storeScopeId: selectedCompanyId, timeout: 180000 });
      const backupData = response.data?.data;
      const status = backupData?.status;
      const statusMessage = backupData?.summary?.status_message;
      if (status === "failed") {
        toast.error(statusMessage || "Backup failed");
      } else {
        toast.success(response.data?.message || "Backup created");
        // Show warning if incremental silently fell back to a full backup
        if (statusMessage) {
          toast.warning(statusMessage);
        }
      }
      setCreateForm((prev) => ({
        ...createDefaultCreateForm(),
        encryptionEnabled: prev.encryptionEnabled,
        restorePasswordHint: prev.restorePasswordHint,
      }));
      await loadOverview(selectedCompanyId);
    } catch (err) {
      toast.error(err.response?.data?.message || "Failed to create backup");
    } finally {
      operationPending.current = false;
      setCreatingBackup(false);
    }
  };

  const handleSaveSettings = async () => {
    if (savingSettings) return;
    // Non-super-admin users always operate under their own store scope
    if (!canManageAllStores && !selectedCompanyId) {
      toast.error("Select a store first.");
      return;
    }
    setSavingSettings(true);
    try {
      const response = await api.post("/backups/settings", {
        ...settingsForm,
        // Super Admin with no store selected sends no companyId → global save across all stores
        companyId: selectedCompanyId || undefined,
        ociNamespace: settingsForm.ociNamespace,
        ociRegion: settingsForm.ociRegion,
        ociAccessKeyId: settingsForm.ociAccessKeyId,
        ociSecretAccessKey: settingsForm.ociSecretAccessKey,
        ociBucket: settingsForm.ociBucket,
      }, { __backupTarget: backupTarget, __backupBaseURL: backupBaseURL, storeScopeId: selectedCompanyId });
      toast.success(response.data?.message || "Backup settings saved");
      await loadOverview(selectedCompanyId);
    } catch (err) {
      toast.error(err.response?.data?.message || "Failed to save backup settings");
    } finally {
      setSavingSettings(false);
    }
  };

  const [cloudTestStatus, setCloudTestStatus] = useState(null); // null | 'testing' | 'ok' | 'fail'
  const [cloudTestMessage, setCloudTestMessage] = useState("");

  const handleTestCloudConnection = async () => {
    setCloudTestStatus("testing");
    setCloudTestMessage("");
    try {
      const response = await api.post("/backups/cloud-test", {
        companyId: selectedCompanyId || undefined,
        ociNamespace: settingsForm.ociNamespace,
        ociRegion: settingsForm.ociRegion,
        ociAccessKeyId: settingsForm.ociAccessKeyId,
        ociSecretAccessKey: settingsForm.ociSecretAccessKey,
        ociBucket: settingsForm.ociBucket,
      }, { __backupTarget: backupTarget, __backupBaseURL: backupBaseURL, storeScopeId: selectedCompanyId });
      setCloudTestStatus("ok");
      setCloudTestMessage(response.data?.message || "Connection successful");
    } catch (err) {
      setCloudTestStatus("fail");
      setCloudTestMessage(err.response?.data?.message || "Connection failed");
    }
  };

  // True when the server asks first instead of restoring; `proceed` sends the same request again with the answer.
  const askedFirst = (err, proceed) => {
    if (err.response?.status !== 409 || err.response?.data?.code !== "NEWER_RECORDS") return false;
    setRestoreQuestion({ open: true, message: err.response.data.message, proceed });
    return true;
  };

  const handleRestore = async (confirmNewer = false) => {
    if (operationPending.current) return;
    if (!restoreForm.backupId) {
      toast.warning("Select a backup to restore");
      return;
    }
    setRestoreElapsedMs(0);
    operationPending.current = true;
    setRestoring(true);
    try {
      const sourceStore = selectedCompanyId || String(selectedBackupRecord?.company_id || "");
      const response = await api.post(`/backups/${restoreForm.backupId}/restore`, {
        ...restoreForm,
        companyId: sourceStore || undefined,
        targetCompanyId: restoreForm.targetCompanyId || undefined,
        confirmNewer: confirmNewer || undefined,
      }, { __backupTarget: backupTarget, __backupBaseURL: backupBaseURL, storeScopeId: sourceStore, timeout: 180000 });
      const status = response.data?.data?.status;
      if (status === "failed") {
        toast.error(response.data?.data?.summary?.status_message || "Restore failed");
      } else {
        toast.success(response.data?.message || "Restore completed");
        if (response.data?.data?.summary?.skipped_tables?.length) toast.info("Installation-wide permissions were preserved; tenant data was restored.");
      }
      setRestoreForm(createDefaultRestoreForm());
      await loadOverview(selectedCompanyId);
    } catch (err) {
      if (!askedFirst(err, () => handleRestore(true))) toast.error(err.response?.data?.message || "Failed to restore backup");
    } finally {
      operationPending.current = false;
      setRestoring(false);
    }
  };

  const handleImport = async (confirmNewer = false) => {
    if (operationPending.current) return;
    if (!selectedCompanyId && overview.companies.length > 1) { toast.warning("Select one store before importing an archive."); return; }
    if (!importFile) {
      toast.warning("Choose a backup file first");
      return;
    }
    operationPending.current = true;
    setImporting(true);
    try {
      const formData = new FormData();
      formData.append("backupFile", importFile);
      if (selectedCompanyId) formData.append("companyId", selectedCompanyId);
      // Use dedicated import password field (not the restore card password)
      if (importPassword) formData.append("password", importPassword);
      if (confirmNewer) formData.append("confirmNewer", "1");
      const response = await api.post("/backups/import", formData, {
        headers: { "Content-Type": "multipart/form-data" },
        storeScopeId: selectedCompanyId,
        __backupTarget: backupTarget,
        __backupBaseURL: backupBaseURL,
        timeout: 180000,
      });
      toast.success(response.data?.message || "Backup imported");
      setImportFile(null);
      setImportPassword("");
      if (importFileInputRef.current) importFileInputRef.current.value = "";
      await loadOverview(selectedCompanyId);
    } catch (err) {
      if (!askedFirst(err, () => handleImport(true))) toast.error(err.response?.data?.message || "Failed to import backup");
    } finally {
      operationPending.current = false;
      setImporting(false);
    }
  };

  // Helper: when Axios returns an error response as a Blob (responseType:'blob'),
  // the JSON error body is wrapped in a Blob — decode it to get the real message.
  const readBlobErrorMessage = async (err) => {
    const data = err?.response?.data;
    if (data instanceof Blob && data.type?.includes("application/json")) {
      try {
        const text = await data.text();
        const parsed = JSON.parse(text);
        return parsed?.message || null;
      } catch {
        return null;
      }
    }
    // Non-blob error: standard axios response
    return err?.response?.data?.message || null;
  };

  const downloadBlob = async (url, fallbackName) => {
    const response = await api.get(url, { responseType: "blob", __backupTarget: backupTarget, __backupBaseURL: backupBaseURL, storeScopeId: selectedCompanyId, timeout: 180000 });
    const disposition = response.headers?.["content-disposition"];
    const match = disposition && /filename="?([^"]+)"?/.exec(disposition);
    const fileName = match ? match[1] : fallbackName;
    const blob = response.data instanceof Blob ? response.data : new Blob([response.data]);
    const objectUrl = window.URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = objectUrl;
    link.download = fileName;
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.URL.revokeObjectURL(objectUrl);
  };

  const handleDownload = async (row) => {
    try {
      await downloadBlob(`/backups/${row.id}/download`, row.file_name || `backup-${row.id}.zip`);
    } catch (err) {
      const message = await readBlobErrorMessage(err);
      toast.error(message || "Failed to download backup");
    }
  };

  const handleDownloadLogs = async (row) => {
    try {
      await downloadBlob(`/backups/${row.id}/logs`, `backup-${row.id}-log.txt`);
    } catch (err) {
      const message = await readBlobErrorMessage(err);
      toast.error(message || "Failed to download logs");
    }
  };

  const selectBackupForRestore = (row) => {
    setRestoreForm((prev) => ({
      ...prev,
      backupId: String(row.id),
      moduleNames: row.backup_type === "module" ? row.module_names || [] : [],
    }));
    setRestoreCardHighlighted(true);
    window.requestAnimationFrame(() => {
      restoreCardRef.current?.scrollIntoView({ behavior: "smooth", block: "center" });
    });
    window.setTimeout(() => setRestoreCardHighlighted(false), 1800);
    toast.info(`Backup ${row.file_name || `#${row.id}`} selected. Run restore from the card below.`);
  };

  const handleDeleteBackup = async (row) => {
    setDeleteDialog({ open: true, row });
  };

  const handleDeleteConfirmed = async () => {
    const row = deleteDialog.row;
    setDeleteDialog({ open: false, row: null });
    if (!row) return;
    try {
      const response = await api.delete(`/backups/${row.id}`, { __backupTarget: backupTarget, __backupBaseURL: backupBaseURL, storeScopeId: selectedCompanyId || String(row.company_id || "") });
      toast.success(response.data?.message || "Backup deleted");
      if (String(restoreForm.backupId) === String(row.id)) {
        setRestoreForm((prev) => ({ ...prev, backupId: "", moduleNames: [] }));
      }
      await loadOverview(selectedCompanyId);
    } catch (err) {
      toast.error(err.response?.data?.message || "Failed to delete backup");
    }
  };

  if (loading) {
    return <PageSkeleton variant="form" rows={10} />;
  }

  return (
    <Box className="master-responsive" sx={{ display: "flex", height: "100%", flexDirection: "column", bgcolor: "background.default", color: "text.primary" }}>
      <ConfirmDialog
        open={deleteDialog.open}
        title="Delete Backup"
        message={`Are you sure you want to delete "${deleteDialog.row?.file_name || `Backup #${deleteDialog.row?.id || ""}`}"? This action cannot be undone.`}
        confirmLabel="Delete"
        onConfirm={handleDeleteConfirmed}
        onCancel={() => setDeleteDialog({ open: false, row: null })}
      />
      <ConfirmDialog
        open={restoreQuestion.open}
        title="Records were saved after this backup"
        message={restoreQuestion.message}
        confirmLabel="Restore anyway"
        Icon={RotateCcw}
        onConfirm={() => { setRestoreQuestion((prev) => ({ ...prev, open: false })); restoreQuestion.proceed(); }}
        onCancel={() => setRestoreQuestion((prev) => ({ ...prev, open: false }))}
      />

      <Box sx={{ borderBottom: 1, borderColor: "divider", bgcolor: "background.paper", px: 2, py: 1.5, boxShadow: 1 }}>
        <Stack direction={{ xs: "column", lg: "row" }} spacing={1.5} sx={{ alignItems: { lg: "center" }, justifyContent: { lg: "space-between" } }}>
          <Box>
            <Box sx={{ display: "flex", alignItems: "center" }}>
              <Typography component="h1" sx={{ fontSize: 13, fontWeight: 600, color: "text.primary" }}>Settings / Backup Center</Typography>
              <InfoHint label="About Settings / Backup Center">Full, incremental and module-wise backups with restore, import, scheduling, retention and audit history.</InfoHint>
            </Box>
          </Box>
          <Stack direction="row" spacing={1.5} sx={{ width: { xs: "100%", lg: "auto" }, flexShrink: 0, alignItems: "flex-end" }}>
            <Box sx={{ flex: 1, minWidth: { xs: 0, lg: 220 } }}>
              <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 600, textTransform: "uppercase", letterSpacing: "0.03em", color: "text.secondary" }}>Current Scope</Typography>
              <Box sx={{ height: FIELD_HEIGHT, display: "flex", alignItems: "center", borderRadius: "4px", border: "1px solid", borderColor: "divider", bgcolor: "action.hover", color: "text.secondary", px: 1, fontSize: 12.25 }}>{selectedScopeLabel}</Box>
            </Box>
            <Button type="button" className="glass-btn glass-btn-primary" sx={{ height: FIELD_HEIGHT, minHeight: FIELD_HEIGHT, flexShrink: 0, whiteSpace: "nowrap" }} startIcon={<RefreshCw size={16} />} onClick={() => loadOverview(selectedCompanyId)}>
              Refresh
            </Button>
          </Stack>
        </Stack>
      </Box>

      <Stack spacing={3} sx={{ flex: 1, p: 2 }}>
        <Box sx={{ display: "grid", gap: 2, gridTemplateColumns: { xs: "1fr", md: "repeat(2, 1fr)", xl: "repeat(4, 1fr)" } }}>
          <Box sx={{ ...cardSx, borderRadius: "10.5px" }}>
            <Stack direction="row" sx={{ alignItems: "flex-start", justifyContent: "space-between" }}>
              <Box>
                <Typography sx={{ fontSize: TYPE.small, fontWeight: 600, textTransform: "uppercase", letterSpacing: "0.03em", color: "text.secondary" }}>Last Backup</Typography>
                <Typography sx={{ mt: 1, fontSize: 15.75, fontWeight: 700, color: "text.primary" }}>{toText(overview.stats?.last_backup_status, "Never").replace(/\b\w/g, (char) => char.toUpperCase())}</Typography>
                <Typography sx={{ mt: 0.5, fontSize: TYPE.small, color: "text.secondary" }}>{toDateTime(overview.stats?.last_backup_at)}</Typography>
              </Box>
              <Box sx={{ color: "success.main", display: "inline-flex" }}>
                <CheckCircle2 size={32} />
              </Box>
            </Stack>
          </Box>
          <Box sx={{ ...cardSx, borderRadius: "10.5px" }}>
            <Stack direction="row" sx={{ alignItems: "flex-start", justifyContent: "space-between" }}>
              <Box>
                <Typography sx={{ fontSize: TYPE.small, fontWeight: 600, textTransform: "uppercase", letterSpacing: "0.03em", color: "text.secondary" }}>Next Schedule</Typography>
                <Typography sx={{ mt: 1, fontSize: 15.75, fontWeight: 700, color: "text.primary" }}>{toDateTime(overview.stats?.next_scheduled_backup)}</Typography>
                <Typography sx={{ mt: 0.5, fontSize: TYPE.small, color: "text.secondary" }}>Automatic scheduler</Typography>
              </Box>
              <Box sx={{ color: "primary.main", display: "inline-flex" }}>
                <Clock3 size={32} />
              </Box>
            </Stack>
          </Box>
          <Box sx={{ ...cardSx, borderRadius: "10.5px" }}>
            <Stack direction="row" sx={{ alignItems: "flex-start", justifyContent: "space-between" }}>
              <Box>
                <Typography sx={{ fontSize: TYPE.small, fontWeight: 600, textTransform: "uppercase", letterSpacing: "0.03em", color: "text.secondary" }}>Storage Usage</Typography>
                <Typography sx={{ mt: 1, fontSize: 15.75, fontWeight: 700, color: "text.primary" }}>{overview.stats?.storage_usage?.total_label || "0 B"}</Typography>
                <Typography sx={{ mt: 0.5, fontSize: TYPE.small, color: "text.secondary" }}>
                  Local {overview.stats?.storage_usage?.local_label || "0 B"} / Cloud {overview.stats?.storage_usage?.cloud_label || "0 B"}
                </Typography>
              </Box>
              <Box sx={{ color: "warning.main", display: "inline-flex" }}>
                <HardDrive size={32} />
              </Box>
            </Stack>
          </Box>
          <Box sx={{ ...cardSx, borderRadius: "10.5px" }}>
            <Stack direction="row" sx={{ alignItems: "flex-start", justifyContent: "space-between" }}>
              <Box>
                <Typography sx={{ fontSize: TYPE.small, fontWeight: 600, textTransform: "uppercase", letterSpacing: "0.03em", color: "text.secondary" }}>History</Typography>
                <Typography sx={{ mt: 1, fontSize: 15.75, fontWeight: 700, color: "text.primary" }}>{overview.stats?.total_backups || 0} backups</Typography>
                <Typography sx={{ mt: 0.5, fontSize: TYPE.small, color: "text.secondary" }}>
                  {overview.stats?.success_count || 0} success / {overview.stats?.failed_count || 0} failed
                </Typography>
              </Box>
              <Box sx={{ color: "#6366f1", display: "inline-flex" }}>
                <History size={32} />
              </Box>
            </Stack>
          </Box>
        </Box>

        <Box sx={{ display: "grid", gap: 3, gridTemplateColumns: { xl: "repeat(3, 1fr)" } }}>
          <Box sx={cardSx}>
            <Stack direction="row" sx={{ mb: 2, alignItems: "center", justifyContent: "space-between", borderBottom: 1, borderColor: "divider", pb: 1 }}>
              <Box>
                <Box sx={{ display: "flex", alignItems: "center" }}>
                  <Typography component="h2" sx={{ fontSize: 14, fontWeight: 700, color: "text.primary" }}>Create Backup</Typography>
                  <InfoHint label="About Create Backup">Run full, incremental or module-wise backups for the selected store scope.</InfoHint>
                </Box>
              </Box>
              <Box sx={{ color: "primary.main", display: "inline-flex" }}>
                <Archive size={20} />
              </Box>
            </Stack>

            <Stack spacing={1.5}>
              <Box>
                <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Backup Type</Typography>
                <TextField select size="small" fullWidth sx={fieldSx} value={createForm.backupType} onChange={(event) => setCreateForm((prev) => ({ ...prev, backupType: event.target.value }))}>
                  {backupTypeOptions.map((option) => (
                    <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>
                  ))}
                </TextField>
              </Box>

              {createForm.backupType === "module" ? (
                <MultiSelectInput
                  label="Modules"
                  value={createForm.moduleNames}
                  onChange={(moduleNames) => setCreateForm((prev) => ({ ...prev, moduleNames }))}
                  options={moduleOptions}
                  placeholder="Choose modules"
                  helperText="Only the selected module data will be included in this backup."
                />
              ) : null}

              <Box>
                <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Backup Scope</Typography>
                {canSelectStore ? (
                  <TextField select size="small" fullWidth sx={fieldSx} value={selectedCompanyId} disabled={creatingBackup || restoring || importing} onChange={(event) => { setSelectedCompanyId(event.target.value); setRestoreForm(createDefaultRestoreForm()); }}>
                    <MenuItem value="">All Stores</MenuItem>
                    {companyOptions.map((option) => (
                      <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>
                    ))}
                  </TextField>
                ) : (
                  <Box sx={{ borderRadius: "4px", border: "1px solid", borderColor: "divider", bgcolor: "action.hover", color: "text.secondary", p: 1, fontSize: 12.25 }}>{currentStoreLabel}</Box>
                )}
              </Box>

              <Box>
                <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Storage Mode</Typography>
                <TextField select size="small" fullWidth sx={fieldSx} value={createForm.storageMode} onChange={(event) => setCreateForm((prev) => ({ ...prev, storageMode: event.target.value }))}>
                  {storageModeOptions.map((option) => {
                    const needsCloud = option.value === "cloud" || option.value === "hybrid";
                    const isDisabled = needsCloud && !settingsForm.cloudConfigured;
                    return (
                      <MenuItem key={option.value} value={option.value} disabled={isDisabled}>
                        {option.label}{isDisabled ? " (configure OCI in Settings first)" : ""}
                      </MenuItem>
                    );
                  })}
                </TextField>
                {settingsForm.cloudConfigured ? (
                  <Typography sx={{ mt: 0.5, fontSize: TYPE.small, color: "success.main" }}>✓ OCI Object Storage is configured for this store.</Typography>
                ) : (
                  <Typography sx={{ mt: 0.5, fontSize: TYPE.small, color: "text.secondary" }}>Cloud options require OCI credentials saved in Storage Settings.</Typography>
                )}
              </Box>

              {createFormIncludesUsers && !createForm.encryptionEnabled ? (
                <Typography
                  sx={{
                    fontSize: TYPE.small, color: "warning.dark", bgcolor: (theme) => alpha(theme.palette.warning.main, theme.palette.mode === "dark" ? 0.2 : 0.08),
                    border: "1px solid", borderColor: "warning.main", borderRadius: "5.25px", p: 1,
                  }}
                >
                  This backup includes the Users table (login accounts with password hashes). Encryption is required to include it.
                </Typography>
              ) : null}

              <FormControlLabel
                sx={{ ml: 0, "& .MuiFormControlLabel-label": { fontSize: 12.25, color: "text.secondary" } }}
                control={
                  <Checkbox
                    size="small"
                    checked={createForm.encryptionEnabled}
                    onChange={(event) => setCreateForm((prev) => ({ ...prev, encryptionEnabled: event.target.checked }))}
                  />
                }
                label="Enable backup encryption"
              />

              {createForm.encryptionEnabled ? (
                <>
                  <Box>
                    <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Encryption Password</Typography>
                    <TextField
                      type="password"
                      size="small"
                      fullWidth
                      sx={fieldSx}
                      value={createForm.encryptionPassword}
                      onChange={(event) => setCreateForm((prev) => ({ ...prev, encryptionPassword: event.target.value }))}
                    />
                  </Box>
                  <Box>
                    <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Password Hint</Typography>
                    <TextField
                      size="small"
                      fullWidth
                      sx={fieldSx}
                      value={createForm.restorePasswordHint}
                      onChange={(event) => setCreateForm((prev) => ({ ...prev, restorePasswordHint: event.target.value }))}
                    />
                  </Box>
                </>
              ) : null}

              <Typography
                sx={{
                  borderRadius: "5.25px", border: "1px solid", borderColor: "primary.main",
                  bgcolor: (theme) => alpha(theme.palette.primary.main, theme.palette.mode === "dark" ? 0.2 : 0.08),
                  p: 1.5, fontSize: TYPE.small, color: "primary.dark",
                }}
              >
                Local storage writes to the system backup folder, cloud storage writes to the server backup folder, and hybrid writes to both.
              </Typography>

              <Button
                type="button"
                className="glass-btn glass-btn-success"
                onClick={handleCreateBackup}
                disabled={creatingBackup || restoring || importing}
              >
                <Play size={16} style={{ marginRight: 4 }} />
                {creatingBackup ? `Backing up… ${formatElapsed(createElapsedMs)}` : "Run Backup"}
              </Button>
              {creatingBackup ? (
                <Typography sx={{ fontSize: TYPE.small, color: "warning.main" }}>
                  Please don&apos;t close this window or navigate away until the backup finishes.
                </Typography>
              ) : null}
            </Stack>
          </Box>

          <Box
            ref={restoreCardRef}
            sx={{ ...cardSx, ...(restoreCardHighlighted ? { boxShadow: (theme) => `0 0 0 2px ${theme.palette.primary.light}` } : {}) }}
          >
            <Stack direction="row" sx={{ mb: 2, alignItems: "center", justifyContent: "space-between", borderBottom: 1, borderColor: "divider", pb: 1 }}>
              <Box>
                <Box sx={{ display: "flex", alignItems: "center" }}>
                  <Typography component="h2" sx={{ fontSize: 14, fontWeight: 700, color: "text.primary" }}>Storage, Schedule & Retention</Typography>
                  <InfoHint label="About Storage, Schedule & Retention">Automatic backups, retention windows and cleanup policy for the selected store scope.</InfoHint>
                </Box>
              </Box>
              <Box sx={{ color: "#6366f1", display: "inline-flex" }}>
                <Cloud size={20} />
              </Box>
            </Stack>

            <Stack spacing={1.5}>
              <Box>
                <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Default Storage</Typography>
                <TextField select size="small" fullWidth sx={fieldSx} value={settingsForm.storageMode} onChange={(event) => setSettingsForm((prev) => ({ ...prev, storageMode: event.target.value }))}>
                  {storageModeOptions.map((option) => {
                    const needsSetup = (option.value === "cloud" || option.value === "hybrid") && !settingsForm.cloudConfigured;
                    return (
                      <MenuItem key={option.value} value={option.value}>
                        {option.label}{needsSetup ? " (needs Oracle Cloud details)" : ""}
                      </MenuItem>
                    );
                  })}
                </TextField>
              </Box>

              {/* Oracle Cloud (OCI) details: only when Cloud or Hybrid is chosen (or scheduled cloud copies are still on). */}
              {settingsForm.storageMode !== "local" || settingsForm.cloudStorageEnabled ? (
              <Stack
                spacing={1.5}
                sx={{
                  borderRadius: "7px", border: "1px solid", borderColor: "#6366f1",
                  bgcolor: (theme) => alpha("#6366f1", theme.palette.mode === "dark" ? 0.16 : 0.08), p: 1.5,
                }}
              >
                <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between" }}>
                  <Typography sx={{ fontSize: 12.25, fontWeight: 600, color: "#6366f1" }}>☁ Oracle Cloud (OCI) Object Storage</Typography>
                  {settingsForm.cloudConfigured ? (
                    <Box component="span" sx={{ fontSize: TYPE.small, fontWeight: 500, px: 1, py: 0.25, borderRadius: "50px", bgcolor: (theme) => alpha(theme.palette.success.main, theme.palette.mode === "dark" ? 0.24 : 0.15), color: "success.main" }}>✓ Configured</Box>
                  ) : (
                    <Box component="span" sx={{ fontSize: TYPE.small, fontWeight: 500, px: 1, py: 0.25, borderRadius: "50px", bgcolor: "action.selected", color: "text.secondary" }}>Not configured</Box>
                  )}
                </Stack>
                <Box sx={{ display: "grid", gridTemplateColumns: "repeat(2, 1fr)", gap: 1 }}>
                  <TextField
                    size="small"
                    fullWidth
                    sx={fieldSx}
                    placeholder="Object Storage Namespace"
                    value={settingsForm.ociNamespace}
                    onChange={(event) => setSettingsForm((prev) => ({ ...prev, ociNamespace: event.target.value }))}
                  />
                  <TextField
                    size="small"
                    fullWidth
                    sx={fieldSx}
                    placeholder="Region (e.g. ap-mumbai-1, us-ashburn-1)"
                    value={settingsForm.ociRegion}
                    onChange={(event) => setSettingsForm((prev) => ({ ...prev, ociRegion: event.target.value }))}
                  />
                </Box>
                <Box sx={{ display: "grid", gridTemplateColumns: "repeat(2, 1fr)", gap: 1 }}>
                  <TextField
                    size="small"
                    fullWidth
                    sx={fieldSx}
                    placeholder="Customer Secret Key (Access Key)"
                    value={settingsForm.ociAccessKeyId}
                    onChange={(event) => setSettingsForm((prev) => ({ ...prev, ociAccessKeyId: event.target.value }))}
                  />
                  <TextField
                    type="password"
                    size="small"
                    fullWidth
                    sx={fieldSx}
                    placeholder="Secret Key"
                    value={settingsForm.ociSecretAccessKey}
                    onChange={(event) => setSettingsForm((prev) => ({ ...prev, ociSecretAccessKey: event.target.value }))}
                    autoComplete="new-password"
                  />
                </Box>
                <TextField
                  size="small"
                  fullWidth
                  sx={fieldSx}
                  placeholder="Bucket Name (e.g. gpretail-backups)"
                  value={settingsForm.ociBucket}
                  onChange={(event) => setSettingsForm((prev) => ({ ...prev, ociBucket: event.target.value }))}
                />
                <Stack direction="row" spacing={1.5} sx={{ alignItems: "center" }}>
                  <Button
                    type="button"
                    variant="contained"
                    size="small"
                    onClick={handleTestCloudConnection}
                    disabled={cloudTestStatus === "testing"}
                    startIcon={<Cloud size={14} />}
                    sx={{ fontSize: TYPE.small, bgcolor: "#6366f1", "&:hover": { bgcolor: "#4f46e5" } }}
                  >
                    {cloudTestStatus === "testing" ? "Testing..." : "Test Connection"}
                  </Button>
                  {cloudTestStatus === "ok" && (
                    <Box component="span" sx={{ fontSize: TYPE.small, fontWeight: 500, color: "success.main" }}>✓ {cloudTestMessage}</Box>
                  )}
                  {cloudTestStatus === "fail" && (
                    <Box component="span" sx={{ fontSize: TYPE.small, color: "error.main" }}>{cloudTestMessage}</Box>
                  )}
                </Stack>
                <FormControlLabel
                  sx={{ ml: 0, "& .MuiFormControlLabel-label": { fontSize: 12.25, color: "#6366f1" } }}
                  control={
                    <Checkbox
                      size="small"
                      checked={!!settingsForm.cloudStorageEnabled}
                      onChange={(event) => setSettingsForm((prev) => ({ ...prev, cloudStorageEnabled: event.target.checked }))}
                    />
                  }
                  label="Enable cloud storage for scheduled backups"
                />
              </Stack>
              ) : null}

              <FormControlLabel
                sx={{ ml: 0, "& .MuiFormControlLabel-label": { fontSize: 12.25, color: "text.secondary" } }}
                control={
                  <Checkbox
                    size="small"
                    checked={!!settingsForm.localStorageEnabled}
                    onChange={(event) => setSettingsForm((prev) => ({ ...prev, localStorageEnabled: event.target.checked }))}
                  />
                }
                label="Enable local storage for scheduled backups"
              />
              <Typography sx={{ mt: -1, fontSize: TYPE.small, color: "text.secondary" }}>
                Enabling both stores a copy in each location (Hybrid). For cloud copies choose Cloud or Hybrid above and fill in the Oracle Cloud details; scheduled backups fall back to local storage automatically if they stop working.
              </Typography>

              <FormControlLabel
                sx={{ ml: 0, "& .MuiFormControlLabel-label": { fontSize: 12.25, color: "text.secondary" } }}
                control={
                  <Checkbox
                    size="small"
                    checked={!!settingsForm.encryptionEnabled}
                    onChange={(event) => setSettingsForm((prev) => ({ ...prev, encryptionEnabled: event.target.checked }))}
                  />
                }
                label="Default encryption"
              />

              {settingsForm.encryptionEnabled ? (
                <>
                  <TextField
                    type="password"
                    size="small"
                    fullWidth
                    sx={fieldSx}
                    placeholder="Default encryption password"
                    value={settingsForm.encryptionPassword}
                    onChange={(event) => setSettingsForm((prev) => ({ ...prev, encryptionPassword: event.target.value }))}
                  />
                  <TextField
                    size="small"
                    fullWidth
                    sx={fieldSx}
                    placeholder="Restore password hint"
                    value={settingsForm.restorePasswordHint}
                    onChange={(event) => setSettingsForm((prev) => ({ ...prev, restorePasswordHint: event.target.value }))}
                  />
                </>
              ) : null}

              {overview.nightlyCopy.enabled ? (
                <Typography sx={{ fontSize: TYPE.small, color: overview.nightlyCopy.failed ? "error.main" : "text.secondary" }}>
                  {overview.nightlyCopy.failed ? "The last nightly copy of the whole database failed. The reason is in the server log. " : "This server also copies the whole database every night. "}
                  {overview.nightlyCopy.copied_at ? `Last copy: ${toDateTime(overview.nightlyCopy.copied_at)} (${overview.nightlyCopy.size_label}). ` : "No copy has been made yet. "}
                  {overview.nightlyCopy.offsite
                    ? `Last sent to storage outside this server: ${overview.nightlyCopy.offsite_at ? toDateTime(overview.nightlyCopy.offsite_at) : "not yet"}.`
                    : "It is kept on this server only, so download a backup now and then and keep it somewhere else."}
                </Typography>
              ) : null}

              <FormControlLabel
                sx={{ ml: 0, "& .MuiFormControlLabel-label": { fontSize: 12.25, color: "text.secondary" } }}
                control={
                  <Checkbox
                    size="small"
                    checked={!!settingsForm.scheduleEnabled}
                    onChange={(event) => setSettingsForm((prev) => ({ ...prev, scheduleEnabled: event.target.checked }))}
                  />
                }
                label="Enable automatic backup scheduling"
              />

              {settingsForm.scheduleEnabled ? (
                overview.schedulerRunning ? (
                  <Typography
                    sx={{
                      borderRadius: "7px", border: "1px solid", borderColor: "success.main",
                      bgcolor: (theme) => alpha(theme.palette.success.main, theme.palette.mode === "dark" ? 0.2 : 0.08),
                      p: 1.5, fontSize: TYPE.small, color: "success.dark",
                    }}
                  >
                    ✓ This server runs scheduled backups itself: it checks every 15 minutes and takes the backup when it is due.
                    {settingsForm.lastScheduledAt ? ` Last scheduled backup: ${toDateTime(settingsForm.lastScheduledAt)}.` : " No scheduled backup has been due yet."}
                  </Typography>
                ) : (
                  <Typography
                    sx={{
                      borderRadius: "7px", border: "1px solid", borderColor: "warning.main", p: 1.5, fontSize: TYPE.small, color: "warning.dark",
                      bgcolor: (theme) => alpha(theme.palette.warning.main, theme.palette.mode === "dark" ? 0.2 : 0.08),
                    }}
                  >
                    ⚠ The server&apos;s scheduler is not running, so scheduled backups (and the ERP&apos;s other timed jobs) are not taking place.
                    {settingsForm.lastScheduledAt ? ` Last scheduled backup: ${toDateTime(settingsForm.lastScheduledAt)}.` : ""} See how to start it below.
                  </Typography>
                )
              ) : null}

              {settingsForm.scheduleEnabled ? (
                <Box
                  sx={{
                    borderRadius: "7px", border: "1px solid", borderColor: "primary.main",
                    bgcolor: (theme) => alpha(theme.palette.primary.main, theme.palette.mode === "dark" ? 0.2 : 0.08),
                    p: 1.5, fontSize: TYPE.small, color: "primary.dark",
                  }}
                >
                  Scheduled backups run from the ERP&apos;s own scheduler, the same one that closes attendance and posts
                  accounts, so they need no separate setup. The scheduler has to be started once on the server:
                  <Box component="ul" sx={{ m: 0, mt: 0.5, pl: 2.5 }}>
                    <li>Hosting (cPanel / hPanel): a cron job every minute running <Box component="span" sx={{ fontFamily: "monospace" }}>php artisan schedule:run</Box> (already set up on our hosted servers).</li>
                    <li>On-premises Windows: the ERP scheduler service started by the installer, or a Task Scheduler task every minute running <Box component="span" sx={{ fontFamily: "monospace" }}>php artisan schedule:run</Box>.</li>
                  </Box>
                  The server PC must be on at the scheduled time; a missed backup runs at the next check after it is back on.
                  {!overview.schedulerRunning && overview.cronSecretConfigured ? (
                    <Box sx={{ mt: 1 }}>
                      An outside timer can also trigger it (the secret goes in a header, never the URL):
                      <Box sx={{ mt: 0.5, borderRadius: 1, bgcolor: "action.hover", p: 1, fontFamily: "monospace", wordBreak: "break-all" }}>
                        curl -s -X POST -H &quot;X-Backup-Cron-Token: YOUR_SECRET&quot; {(import.meta.env.VITE_API_BASE_URL || "/api").replace(/\/api$/, "")}/api/backups/scheduled-run
                      </Box>
                    </Box>
                  ) : null}
                  {settingsForm.encryptionEnabled && (settingsForm.encryptionPassword || settingsForm.scheduledEncryptionConfigured) ? (
                    <Typography sx={{ mt: 1, pt: 1, borderTop: 1, borderColor: "primary.main", color: "success.main", fontSize: "inherit" }}>
                      ✓ A password is saved above, so scheduled backups will run encrypted and include the Users table. The password is stored encrypted at rest on the server - this protects the backup file if it leaks or gets stolen separately, but not against someone who fully compromises this server.
                    </Typography>
                  ) : (
                    <Typography sx={{ mt: 1, pt: 1, borderTop: 1, borderColor: "primary.main", fontSize: "inherit" }}>
                      Scheduled backups will run unencrypted (no password saved above), so the
                      Users table is skipped automatically to avoid storing password hashes
                      unencrypted. Enable &quot;Default encryption&quot; and save a password
                      above to include it in scheduled runs too.
                    </Typography>
                  )}
                </Box>
              ) : null}

              {settingsForm.scheduleEnabled ? (
                <>
                  <Box sx={{ display: "grid", gridTemplateColumns: "repeat(2, 1fr)", gap: 1.5 }}>
                    <TextField select size="small" fullWidth sx={fieldSx} value={settingsForm.scheduleFrequency} onChange={(event) => setSettingsForm((prev) => ({ ...prev, scheduleFrequency: event.target.value }))}>
                      {scheduleFrequencyOptions.map((option) => (
                        <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>
                      ))}
                    </TextField>
                    <TextField
                      type="time"
                      size="small"
                      fullWidth
                      sx={fieldSx}
                      value={settingsForm.scheduleTime}
                      onChange={(event) => setSettingsForm((prev) => ({ ...prev, scheduleTime: event.target.value }))}
                    />
                  </Box>

                  {settingsForm.scheduleFrequency === "weekly" ? (
                    <TextField select size="small" fullWidth sx={fieldSx} value={settingsForm.scheduleDayOfWeek} onChange={(event) => setSettingsForm((prev) => ({ ...prev, scheduleDayOfWeek: Number(event.target.value) }))}>
                      {weekDayOptions.map((option) => (
                        <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>
                      ))}
                    </TextField>
                  ) : null}

                  {settingsForm.scheduleFrequency === "monthly" ? (
                    <TextField
                      type="number"
                      size="small"
                      fullWidth
                      sx={fieldSx}
                      slotProps={{ htmlInput: { min: 1, max: 28 } }}
                      value={settingsForm.scheduleDayOfMonth}
                      onChange={(event) => setSettingsForm((prev) => ({ ...prev, scheduleDayOfMonth: Number(event.target.value) }))}
                    />
                  ) : null}

                  <TextField select size="small" fullWidth sx={fieldSx} value={settingsForm.scheduleBackupType} onChange={(event) => setSettingsForm((prev) => ({ ...prev, scheduleBackupType: event.target.value }))}>
                    {backupTypeOptions.map((option) => (
                      <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>
                    ))}
                  </TextField>

                  {settingsForm.scheduleBackupType === "module" ? (
                    <MultiSelectInput
                      label="Scheduled Modules"
                      value={settingsForm.scheduleModuleNames}
                      onChange={(scheduleModuleNames) => setSettingsForm((prev) => ({ ...prev, scheduleModuleNames }))}
                      options={moduleOptions}
                      placeholder="Choose modules"
                      helperText="Scheduled module-wise backups will only include the selected modules."
                    />
                  ) : null}
                </>
              ) : null}

              <Box>
                <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>
                  Retention (how many old scheduled backups to keep)
                </Typography>
                <Typography sx={{ mb: 1, fontSize: TYPE.small, color: "text.secondary" }}>
                  Only the box matching your Schedule Frequency above is actually used right now - it&apos;s highlighted below. The other two are just saved for whenever you switch frequency later.
                </Typography>
                <Box sx={{ display: "grid", gridTemplateColumns: "repeat(3, 1fr)", gap: 1.5 }}>
                  {[
                    { key: "retentionDaily", label: "Daily backups to keep", freq: "daily" },
                    { key: "retentionWeekly", label: "Weekly backups to keep", freq: "weekly" },
                    { key: "retentionMonthly", label: "Monthly backups to keep", freq: "monthly" },
                  ].map(({ key, label, freq }) => {
                    const active = settingsForm.scheduleFrequency === freq;
                    return (
                      <Box
                        key={key}
                        sx={{
                          borderRadius: "5.25px", border: "1px solid", p: 1,
                          ...(active
                            ? { borderColor: "primary.main", bgcolor: (theme) => alpha(theme.palette.primary.main, theme.palette.mode === "dark" ? 0.16 : 0.08) }
                            : { borderColor: "divider" }),
                        }}
                      >
                        <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: active ? "primary.main" : "text.secondary" }}>
                          {label}
                          {active ? " (active)" : ""}
                        </Typography>
                        <TextField
                          type="number"
                          size="small"
                          fullWidth
                          sx={fieldSx}
                          slotProps={{ htmlInput: { min: 1 } }}
                          value={settingsForm[key]}
                          onChange={(event) => setSettingsForm((prev) => ({ ...prev, [key]: Number(event.target.value) }))}
                        />
                      </Box>
                    );
                  })}
                </Box>
              </Box>

              <FormControlLabel
                sx={{ ml: 0, "& .MuiFormControlLabel-label": { fontSize: 12.25, color: "text.secondary" } }}
                control={
                  <Checkbox
                    size="small"
                    checked={!!settingsForm.autoCleanupEnabled}
                    onChange={(event) => setSettingsForm((prev) => ({ ...prev, autoCleanupEnabled: event.target.checked }))}
                  />
                }
                label="Auto cleanup old scheduled backups"
              />

              <Button type="button" className="glass-btn glass-btn-success" onClick={handleSaveSettings} disabled={savingSettings}>
                <Save size={16} style={{ marginRight: 4 }} /> Save Settings
              </Button>
            </Stack>
          </Box>

          <Box sx={cardSx}>
            <Stack direction="row" sx={{ mb: 2, alignItems: "center", justifyContent: "space-between", borderBottom: 1, borderColor: "divider", pb: 1 }}>
              <Box>
                <Box sx={{ display: "flex", alignItems: "center" }}>
                  <Typography component="h2" sx={{ fontSize: 14, fontWeight: 700, color: "text.primary" }}>Restore & Import</Typography>
                  <InfoHint label="About Restore & Import">Puts the records in a backup back as they were. Records made later stay, so on a shop that kept billing, stock and balances no longer match the newer bills. If anything was saved after the backup, you are asked first.</InfoHint>
                </Box>
              </Box>
              <Box sx={{ color: "success.main", display: "inline-flex" }}>
                <Shield size={20} />
              </Box>
            </Stack>

            <Stack spacing={1.5}>
              <Typography
                sx={{
                  borderRadius: "5.25px", border: "1px solid", borderColor: "warning.main",
                  bgcolor: (theme) => alpha(theme.palette.warning.main, theme.palette.mode === "dark" ? 0.2 : 0.08),
                  p: 1.5, fontSize: TYPE.small, color: "warning.dark",
                }}
              >
                Click the restore icon in Backup History to select a backup here, then press <Box component="span" sx={{ fontWeight: 600 }}>Run Restore</Box>.
              </Typography>
              <Box>
                <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Selected Backup</Typography>
                <TextField
                  select
                  size="small"
                  fullWidth
                  sx={fieldSx}
                  value={restoreForm.backupId}
                  onChange={(event) => {
                    const nextBackup = (overview.backups || []).find((row) => String(row.id) === String(event.target.value));
                    setRestoreForm((prev) => ({
                      ...prev,
                      backupId: event.target.value,
                      moduleNames: nextBackup?.backup_type === "module" ? nextBackup.module_names || [] : [],
                    }));
                  }}
                >
                  <MenuItem value="">Select backup</MenuItem>
                  {(overview.backups || []).map((row) => (
                    <MenuItem key={row.id} value={row.id}>
                      #{row.id} {row.file_name || row.backup_type}
                    </MenuItem>
                  ))}
                </TextField>
                {restoreForm.backupId ? (
                  <Typography sx={{ mt: 0.5, fontSize: TYPE.small, fontWeight: 500, color: "success.main" }}>Backup #{restoreForm.backupId} is selected for restore.</Typography>
                ) : null}
              </Box>

              <Box>
                <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Restore Type</Typography>
                <TextField select size="small" fullWidth sx={fieldSx} value={restoreForm.restoreType} onChange={(event) => setRestoreForm((prev) => ({ ...prev, restoreType: event.target.value }))}>
                  {restoreTypeOptions.map((option) => (
                    <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>
                  ))}
                </TextField>
              </Box>

              <MultiSelectInput
                label="Restore Modules"
                value={restoreForm.moduleNames}
                onChange={(moduleNames) => setRestoreForm((prev) => ({ ...prev, moduleNames }))}
                options={moduleOptions}
                helperText={
                  restoreModuleLocked
                    ? "This backup already contains only the selected module scope, so restore is locked to those modules."
                    : "Leave empty to restore the entire content of the selected backup."
                }
                placeholder="All modules"
                disabled={restoreModuleLocked}
              />

              <Box>
                <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Restore Into Store</Typography>
                <TextField select size="small" fullWidth sx={fieldSx} value={restoreForm.targetCompanyId} onChange={(event) => setRestoreForm((prev) => ({ ...prev, targetCompanyId: event.target.value }))}>
                  <MenuItem value="">Original store(s) from backup</MenuItem>
                  {companyOptions.map((option) => (
                    <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>
                  ))}
                </TextField>
                <Typography sx={{ mt: 0.5, fontSize: TYPE.small, color: "text.secondary" }}>
                  Leave this on <Box component="span" sx={{ fontWeight: 500 }}>Original store(s) from backup</Box> to restore rows back to the same store saved inside the backup file.
                </Typography>
              </Box>

              <Box>
                <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Password</Typography>
                <TextField
                  type="password"
                  size="small"
                  fullWidth
                  sx={fieldSx}
                  value={restoreForm.password}
                  onChange={(event) => setRestoreForm((prev) => ({ ...prev, password: event.target.value }))}
                  placeholder="Needed for encrypted backups"
                  slotProps={{
                    input: {
                      endAdornment: (
                        <Box sx={{ color: "text.disabled", display: "inline-flex" }}>
                          <KeyRound size={16} />
                        </Box>
                      ),
                    },
                  }}
                />
              </Box>

              <Button
                type="button"
                className="glass-btn glass-btn-danger"
                onClick={() => handleRestore()}
                disabled={restoring || creatingBackup || importing}
              >
                <RotateCcw size={16} style={{ marginRight: 4 }} />
                {restoring ? `Restoring… ${formatElapsed(restoreElapsedMs)}` : "Run Restore"}
              </Button>
              {restoring ? (
                <Typography sx={{ fontSize: TYPE.small, color: "warning.main" }}>
                  Please don&apos;t close this window or navigate away until the restore finishes. Larger restores can take a while.
                </Typography>
              ) : null}

              <Stack spacing={1.5} sx={{ borderTop: 1, borderColor: "divider", pt: 1.5 }}>
                <Typography component="label" sx={{ display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Import Backup File</Typography>
                <Box
                  component="input"
                  type="file"
                  ref={importFileInputRef}
                  onChange={(event) => setImportFile(event.target.files?.[0] || null)}
                  sx={{ fontSize: 12.25, color: "text.secondary" }}
                />
                <Box>
                  <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Import Password</Typography>
                  <TextField
                    type="password"
                    size="small"
                    fullWidth
                    sx={fieldSx}
                    value={importPassword}
                    onChange={(event) => setImportPassword(event.target.value)}
                    placeholder="Only required for encrypted backup files"
                    slotProps={{
                      input: {
                        endAdornment: (
                          <Box sx={{ color: "text.disabled", display: "inline-flex" }}>
                            <KeyRound size={16} />
                          </Box>
                        ),
                      },
                    }}
                  />
                </Box>
                <Button type="button" className="glass-btn glass-btn-primary" onClick={() => handleImport()} disabled={importing || creatingBackup || restoring}>
                  <Upload size={16} style={{ marginRight: 4 }} /> Import Backup
                </Button>
              </Stack>
            </Stack>
          </Box>
        </Box>

        <Box sx={cardSx}>
          <Stack direction="row" sx={{ mb: 2, alignItems: "center", justifyContent: "space-between" }}>
            <Box>
              <Box sx={{ display: "flex", alignItems: "center" }}>
                <Typography component="h2" sx={{ fontSize: 14, fontWeight: 700, color: "text.primary" }}>Backup History</Typography>
                <InfoHint label="About Backup History">Track created by, time, size, status, storage target, store and module scope.</InfoHint>
              </Box>
            </Box>
          </Stack>

          <Box sx={{ mb: 2, display: "grid", gap: 1.5, gridTemplateColumns: { xs: "1fr", md: "repeat(2, 1fr)", xl: "repeat(5, 1fr)" } }}>
            <TextField select size="small" fullWidth sx={fieldSx} slotProps={{ select: { displayEmpty: true, inputProps: { "aria-label": "Backup status" } } }} value={historyFilters.status} onChange={(event) => setHistoryFilters((prev) => ({ ...prev, status: event.target.value }))}>
              <MenuItem value="">All Statuses</MenuItem>
              <MenuItem value="success">Success</MenuItem>
              <MenuItem value="failed">Failed</MenuItem>
              <MenuItem value="running">Running</MenuItem>
            </TextField>
            <TextField select size="small" fullWidth sx={fieldSx} slotProps={{ select: { displayEmpty: true, inputProps: { "aria-label": "Backup module" } } }} value={historyFilters.module} onChange={(event) => setHistoryFilters((prev) => ({ ...prev, module: event.target.value }))}>
              <MenuItem value="">All Modules</MenuItem>
              {moduleOptions.map((option) => (
                <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>
              ))}
            </TextField>
            <TextField select size="small" fullWidth sx={fieldSx} slotProps={{ select: { displayEmpty: true, inputProps: { "aria-label": "Backup store" } } }} value={historyFilters.branchCompanyId} onChange={(event) => setHistoryFilters((prev) => ({ ...prev, branchCompanyId: event.target.value }))}>
              <MenuItem value="">All Stores</MenuItem>
              {companyOptions.map((option) => (
                <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>
              ))}
            </TextField>
            <TextField
              type="date"
              size="small"
              fullWidth
              sx={fieldSx}
              value={historyFilters.dateFrom}
              onChange={(event) => setHistoryFilters((prev) => ({ ...prev, dateFrom: event.target.value }))}
            />
            <TextField
              type="date"
              size="small"
              fullWidth
              sx={fieldSx}
              value={historyFilters.dateTo}
              onChange={(event) => setHistoryFilters((prev) => ({ ...prev, dateTo: event.target.value }))}
            />
          </Box>

          <SearchGridPanel sx={{ height: "auto", flexShrink: 0 }}>
          <FilterableDataTable
            rows={filteredBackups}
            columns={backupColumns}
            loading={false}
            emptyText="No backups found."
            searchPlaceholder="Search backups..."
            showExport={false}
            tablePreferenceKey="settings.backup.history"
            paginationMode="client"
            page={backupHistoryPage}
            limit={backupHistoryLimit}
            totalRows={filteredBackups.length}
            totalPages={Math.max(Math.ceil(filteredBackups.length / Math.max(backupHistoryLimit, 1)), 1)}
            onPageChange={setBackupHistoryPage}
            onLimitChange={(value) => {
              setBackupHistoryLimit(value);
              setBackupHistoryPage(1);
            }}
            renderActions={(row) => (
              <Stack direction="row" spacing={1} sx={{ alignItems: "center" }}>
                <Button type="button" className="glass-btn glass-btn-primary" sx={{ minWidth: "auto" }} onClick={() => handleDownload(row)} title="Download">
                  <Download size={14} />
                </Button>
                <Button type="button" className="glass-btn glass-btn-secondary" sx={{ minWidth: "auto" }} onClick={() => handleDownloadLogs(row)} title="Logs">
                  <Archive size={14} />
                </Button>
                <Button type="button" className="glass-btn glass-btn-success" sx={{ minWidth: "auto" }} onClick={() => selectBackupForRestore(row)} title="Restore">
                  <RotateCcw size={14} />
                </Button>
                <Button type="button" className="glass-btn glass-btn-danger" sx={{ minWidth: "auto" }} onClick={() => handleDeleteBackup(row)} title="Delete">
                  <Trash2 size={14} />
                </Button>
              </Stack>
            )}
            searchButtonClassName="glass-btn glass-btn-primary"
          />
          </SearchGridPanel>
        </Box>

        <Box sx={cardSx}>
          <Stack direction="row" sx={{ mb: 2, alignItems: "center", justifyContent: "space-between" }}>
            <Box>
              <Box sx={{ display: "flex", alignItems: "center" }}>
                <Typography component="h2" sx={{ fontSize: 14, fontWeight: 700, color: "text.primary" }}>Restore History</Typography>
                <InfoHint label="About Restore History">Audit trail of restore operations, status and affected rows.</InfoHint>
              </Box>
            </Box>
          </Stack>
          <SearchGridPanel sx={{ height: "auto", flexShrink: 0 }}>
          <FilterableDataTable
            rows={overview.restores || []}
            columns={restoreColumns}
            loading={false}
            emptyText="No restore history found."
            searchPlaceholder="Search restores..."
            showExport={false}
            tablePreferenceKey="settings.backup.restores"
            paginationMode="client"
            page={restoreHistoryPage}
            limit={restoreHistoryLimit}
            totalRows={(overview.restores || []).length}
            totalPages={Math.max(Math.ceil((overview.restores || []).length / Math.max(restoreHistoryLimit, 1)), 1)}
            onPageChange={setRestoreHistoryPage}
            onLimitChange={(value) => {
              setRestoreHistoryLimit(value);
              setRestoreHistoryPage(1);
            }}
            searchButtonClassName="glass-btn glass-btn-primary"
          />
          </SearchGridPanel>
        </Box>
      </Stack>
    </Box>
  );
}
