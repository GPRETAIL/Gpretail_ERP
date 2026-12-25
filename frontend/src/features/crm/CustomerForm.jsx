import { TYPE } from "@/shared/theme/typeScale";
import PageHeader from "@/shared/components/PageHeader";
import useAsyncQuery from "@/shared/hooks/useAsyncQuery";
import React, { useCallback, useEffect, useState } from "react";
import { Save } from "lucide-react";
import { useNavigate, useParams } from "react-router-dom";
import { toast } from "react-toastify";
import { Box, Button, Stack, Typography } from "@mui/material";
import api from "@/shared/api/apiClient";
import optionsWith, { isSwitchedOff } from "@/shared/utils/optionsWith";
import fetchAllRows from "@/shared/api/fetchAllRows";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import { TextInput, SelectInput, CheckboxInput } from "@/shared/components/CustomInputs";
import LoadingSkeleton from "@/shared/components/LoadingSkeleton";

const CUSTOMER_TYPES = [
  "Employee", "Retail", "Provider", "Customer", "Tailoring",
  "Franchise", "Agencies", "E-commerce", "Persons",
];

const GENDERS = ["Male", "Female", "Other", "Prefer not to say"];

const SUPPLY_TYPES = [
  "Business to Business",
  "Business to Customer",
  "SEZ with payment",
  "SEZ without payment",
  "Export with payment",
  "Export without payment",
  "Deemed Export",
];

const blankForm = {
  customerType: "",
  customerCategoryId: "",
  code: "",
  name: "",
  mobileNo: "",
  otherNumber: "",
  billingName: "",
  emailId: "",
  gender: "",
  dateOfBirth: "",
  married: false,
  marriageDate: "",
  kidsBoy: "",
  kidsGirl: "",
  loyaltyCardNumber: "",
  points: "0",
  supplyType: "",
  gstNo: "",
  tanPan: "",
  supportCredit: false,
  creditDays: "",
  creditAmount: "",
  address: "",
  cityId: "",
  districtId: "",
  pinCode: "",
  stateId: "",
  countryId: "",
  registeringAtId: "",
  approvedById: "",
  bankAccountName: "",
  accountNoIfsc: "",
  disableLoyalty: false,
  active: true,
};

const CustomerForm = () => {
  const navigate = useNavigate();
  const { id } = useParams();
  const isEdit = !!id;

  const [formData, setFormData] = useState({ ...blankForm });
  const [saving, setSaving] = useState(false);
  const [opts, setOpts] = useState({
    customerCategories: [],
    cities: [],
    districts: [],
    states: [],
    countries: [],
    locations: [],
    employees: [],
  });

  useEffect(() => {
    const cfg = (type) =>
      fetchAllRows(`/configurations/${type}`)
        .then((rows) => rows.map((x) => ({ value: String(x.id), label: x.name, off: isSwitchedOff(x) })))
        .catch(() => []);

    const empList = () =>
      fetchAllRows("/employees")
        .then((rows) =>
          rows.map((e) => ({
            value: String(e.id),
            off: isSwitchedOff(e),
            label: `${e.name || ""} ${e.surname || ""}`.trim() || e.employee_code,
          }))
        )
        .catch(() => []);

    Promise.all([
      cfg("customer_category"),
      cfg("city"),
      cfg("district"),
      cfg("state"),
      cfg("country"),
      cfg("location"),
      empList(),
    ]).then(([customerCategories, cities, districts, states, countries, locations, employees]) => {
      setOpts({ customerCategories, cities, districts, states, countries, locations, employees });
    });
  }, []);

  const fetchCustomer = useCallback(async ({ signal }) => {
    const response = await api.get(`/customers/${id}`, { signal });
    return response.data?.data;
  }, [id]);
  const { loading: loadingRecord } = useAsyncQuery(fetchCustomer, {
    enabled: isEdit,
    onSuccess: response => {
        const c = response;
        if (!c) return;
        setFormData({
          customerType: c.customer_type || "",
          customerCategoryId: c.customer_category_id ? String(c.customer_category_id) : "",
          code: c.code || "",
          name: c.name || "",
          mobileNo: c.phone || "",
          otherNumber: c.other_number || "",
          billingName: c.billing_name || "",
          emailId: c.email || "",
          gender: c.gender || "",
          dateOfBirth: c.date_of_birth || "",
          married: !!c.married,
          marriageDate: c.marriage_date || "",
          kidsBoy: c.kids_boy || "",
          kidsGirl: c.kids_girl || "",
          loyaltyCardNumber: c.loyalty_card_number || "",
          points: c.loyalty_points != null ? String(c.loyalty_points) : "0",
          supplyType: c.supply_type || "",
          gstNo: c.gstin || "",
          tanPan: c.tan_pan || "",
          supportCredit: !!c.support_credit,
          creditDays: c.credit_days != null ? String(c.credit_days) : "",
          creditAmount: Number(c.credit_limit) > 0 ? String(c.credit_limit) : "",
          address: c.address || "",
          cityId: c.city ? String(c.city) : "",
          districtId: c.district_id ? String(c.district_id) : "",
          pinCode: c.pincode || "",
          stateId: c.state_id ? String(c.state_id) : "",
          countryId: c.country_id ? String(c.country_id) : "",
          registeringAtId: c.registering_at_id ? String(c.registering_at_id) : "",
          approvedById: c.approved_by_id ? String(c.approved_by_id) : "",
          bankAccountName: c.bank_account_name || "",
          accountNoIfsc: c.account_no_ifsc || "",
          disableLoyalty: !!c.disable_loyalty,
          active: c.is_active ?? true,
        });
    },
    onError: () => toast.error("Failed to load customer"),
  });

  const handleChange = (e) => {
    const { name, value, type, checked } = e.target;
    setFormData((prev) => ({ ...prev, [name]: type === "checkbox" ? checked : value }));
  };

  const handleSave = async () => {
    if (!formData.customerType.trim()) {
      toast.error("Customer Type is required");
      return;
    }
    if (!formData.code.trim()) {
      toast.error("Customer Code is required");
      return;
    }
    if (!formData.name.trim()) {
      toast.error("Customer Name is required");
      return;
    }

    setSaving(true);
    try {
      if (isEdit) {
        await api.put(`/customers/${id}`, formData);
        toast.success("Customer updated successfully");
      } else {
        await api.post("/customers", formData);
        toast.success("Customer saved successfully");
      }
      navigate("/crm/customer");
    } catch (err) {
      toast.error(err?.response?.data?.message || "Failed to save customer");
    } finally {
      setSaving(false);
    }
  };

  return (
    <Box className="master-responsive" sx={{ display: "flex", flexDirection: "column", height: "100%", bgcolor: "background.default", color: "text.primary" }}>
      <PageHeader
        onBack={() => navigate(-1)}
        title={<>
          <Breadcrumbs
            items={[
              { label: "CRM", onClick: () => navigate("/crm") },
              { label: "Customer", onClick: () => navigate("/crm/customer") },
              { label: isEdit ? "Edit" : "New" },
            ]}
          />
        </>}
        actions={<>
          <Stack direction="row" spacing={1.5} sx={{ alignItems: "center", fontSize: TYPE.small, fontWeight: 500, color: "text.secondary" }}>
          <Button
            className="glass-btn glass-btn-success"
            onClick={handleSave}
            disabled={saving || loadingRecord}
          >
            <Save size={12} style={{marginRight: 4}} /> {saving ? "Saving..." : "Save"}
          </Button>
        </Stack>
        </>}
      />

      <Box sx={{ flex: 1, p: 2, minHeight: 0 }}>
        <Stack sx={{ bgcolor: "background.paper", boxShadow: 3, borderRadius: "7px", border: "1px solid", borderColor: "divider", width: "100%", height: "100%", minHeight: 0, overflow: "auto", px: 2.5, py: 2 }}>
          {loadingRecord ? (
            <LoadingSkeleton variant="table" rows={6} label="Loading customer" />
          ) : (
            <Box sx={{ display: "grid", gap: "8px 32px", gridTemplateColumns: { xl: "repeat(3, 1fr)" }, width: "100%" }}>
              {/* Row 1 */}
              <SelectInput
                label="Customer Type"
                name="customerType"
                required
                options={CUSTOMER_TYPES.map((t) => ({ value: t, label: t }))}
                value={formData.customerType}
                onChange={handleChange}
              />
              <SelectInput
                label="Category"
                name="customerCategoryId"
                options={optionsWith(opts.customerCategories, formData.customerCategoryId)}
                value={formData.customerCategoryId}
                onChange={handleChange}
              />
              <TextInput label="Customer Code" name="code" required value={formData.code} onChange={handleChange} />

              {/* Row 2 */}
              <TextInput label="Customer Name" name="name" required value={formData.name} onChange={handleChange} />
              <TextInput label="Mobile" name="mobileNo" value={formData.mobileNo} onChange={handleChange} />
              <TextInput label="Other Number" name="otherNumber" value={formData.otherNumber} onChange={handleChange} />

              {/* Row 3 */}
              <TextInput label="Billing Name" name="billingName" value={formData.billingName} onChange={handleChange} />
              <TextInput label="Email ID" name="emailId" type="email" value={formData.emailId} onChange={handleChange} />
              <SelectInput
                label="Gender"
                name="gender"
                options={GENDERS.map((g) => ({ value: g, label: g }))}
                value={formData.gender}
                onChange={handleChange}
              />

              {/* Row 4 */}
              <TextInput label="Date Of Birth" name="dateOfBirth" type="date" value={formData.dateOfBirth} onChange={handleChange} />
              <CheckboxInput label="Married" name="married" checked={formData.married} onChange={handleChange} />
              {formData.married ? (
                <TextInput label="Marriage Date" name="marriageDate" type="date" value={formData.marriageDate} onChange={handleChange} />
              ) : (
                <Box />
              )}

              {/* Row 5 */}
              <TextInput label="Kids Boy" name="kidsBoy" value={formData.kidsBoy} onChange={handleChange} />
              <TextInput label="Kids Girl" name="kidsGirl" value={formData.kidsGirl} onChange={handleChange} />
              <TextInput label="Loyalty Card No" name="loyaltyCardNumber" value={formData.loyaltyCardNumber} onChange={handleChange} />

              {/* Row 6 */}
              <TextInput label="Points" name="points" value={formData.points} onChange={handleChange} disabled />
              <SelectInput
                label="Supply Type"
                name="supplyType"
                options={SUPPLY_TYPES.map((s) => ({ value: s, label: s }))}
                value={formData.supplyType}
                onChange={handleChange}
              />
              <TextInput label="GST No" name="gstNo" value={formData.gstNo} onChange={handleChange} />

              {/* Row 7 */}
              <TextInput label="TAN / PAN" name="tanPan" value={formData.tanPan} onChange={handleChange} />
              <CheckboxInput label="Support Credit" name="supportCredit" checked={formData.supportCredit} onChange={handleChange} />
              {formData.supportCredit ? (
                <Stack direction="row" spacing={1} sx={{ alignItems: "center" }}>
                  <Box sx={{ flex: 1 }}>
                    <TextInput label="Days" name="creditDays" value={formData.creditDays} onChange={handleChange} />
                  </Box>
                  <Box sx={{ flex: 1 }}>
                    <TextInput label="Amount" name="creditAmount" value={formData.creditAmount} onChange={handleChange} />
                  </Box>
                </Stack>
              ) : (
                <Box />
              )}

              {/* Row 8 - Address */}
              <TextInput label="Address" name="address" value={formData.address} onChange={handleChange} />
              <SelectInput label="City" name="cityId" options={optionsWith(opts.cities, formData.cityId)} value={formData.cityId} onChange={handleChange} />
              <SelectInput label="District" name="districtId" options={optionsWith(opts.districts, formData.districtId)} value={formData.districtId} onChange={handleChange} />

              {/* Row 9 */}
              <TextInput label="PIN Code" name="pinCode" value={formData.pinCode} onChange={handleChange} />
              <SelectInput label="State" name="stateId" options={optionsWith(opts.states, formData.stateId)} value={formData.stateId} onChange={handleChange} />
              <SelectInput label="Country" name="countryId" options={optionsWith(opts.countries, formData.countryId)} value={formData.countryId} onChange={handleChange} />

              {/* Row 10 */}
              <SelectInput label="Registering At" name="registeringAtId" options={optionsWith(opts.locations, formData.registeringAtId)} value={formData.registeringAtId} onChange={handleChange} />
              <SelectInput label="Approved" name="approvedById" options={optionsWith(opts.employees, formData.approvedById)} value={formData.approvedById} onChange={handleChange} />
              <TextInput label="Bank A/C Name" name="bankAccountName" value={formData.bankAccountName} onChange={handleChange} />

              {/* Row 11 */}
              <TextInput label="Account No / IFSC" name="accountNoIfsc" value={formData.accountNoIfsc} onChange={handleChange} />
              <CheckboxInput label="Disable Loyalty" name="disableLoyalty" checked={formData.disableLoyalty} onChange={handleChange} />
              <CheckboxInput label="Active" name="active" checked={formData.active} onChange={handleChange} />
            </Box>
          )}
        </Stack>
      </Box>
    </Box>
  );
};

export default CustomerForm;
