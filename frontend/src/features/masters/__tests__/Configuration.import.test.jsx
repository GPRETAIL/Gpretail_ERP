import { expect, it, vi } from "vitest";
import { act, render } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
const mocks = vi.hoisted(() => ({ props: null }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn().mockResolvedValue({ data: { data: [] } }) } }));
vi.mock("@/shared/components/UploadImportButton", () => ({ default: (props) => { mocks.props = props; return null; } }));
import ConfigurationForm from "@/features/masters/ConfigurationForm";
it("includes the selected configuration fields in the template and keeps them as extra_data", async () => {
  render(<MemoryRouter initialEntries={["/masters/configuration?type=LOCATION"]}><ConfigurationForm /></MemoryRouter>);
  await act(async () => {}); // let the page finish its loads before the test ends
  expect(mocks.props.fieldConfig.preserveUnknown).toBe(true);
  expect(mocks.props.fieldConfig.sampleHeaders).toContain("gst_no");
  expect(mocks.props.fieldConfig.boolFields).toContain("is_warehouse");
  expect(mocks.props.transform({ code: "LOC", name: "Location", sortOrder: 2, is_active: false, gst_no: "GST-LOC", is_warehouse: false, pincode: "00001" })).toEqual({ code: "LOC", name: "Location", sort_order: 2, is_active: false, extra_data: { gst_no: "GST-LOC", is_warehouse: false, pincode: "00001" } });
});

it("opens a simple type such as Return Reason, whose import has no extra fields", async () => {
  render(<MemoryRouter initialEntries={["/masters/configuration/new?type=RETURN_REASON"]}><ConfigurationForm /></MemoryRouter>);
  await act(async () => {});
  expect(mocks.props.fieldConfig.sampleHeaders).toEqual(["code", "name", "sort_order", "is_active"]);
});
