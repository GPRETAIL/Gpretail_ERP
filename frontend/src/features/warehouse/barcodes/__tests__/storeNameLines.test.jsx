import { expect, it, vi } from "vitest";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ printHtml: vi.fn() }) }));
import { buildBarcodeSheetPreviewHtml, buildStickerLabels } from "@/features/warehouse/barcodes/BarcodeGeneration";
import { getPrintedStoreName, normalizeWarehouseBarcodeCustomization } from "@/features/warehouse/barcodes/utils/barcodeCustomisation";

const STORE = "SHREE VENKATESHWARA BIG BAZAR";
const typed = { storeNameText: "Shree\nVenkateshwara\n Big Bazar \n", topBandHeightMm: 8, showStoreName: true };

it("prints the store name on the lines the shop typed", () => {
  expect(getPrintedStoreName(typed, STORE)).toBe("Shree\nVenkateshwara\nBig Bazar");
  expect(normalizeWarehouseBarcodeCustomization(typed).storeNameLines).toBe(3);
  expect(getPrintedStoreName({}, STORE)).toBe(STORE);
});

it("keeps an Enter just typed, and at most 3 lines", () => {
  expect(normalizeWarehouseBarcodeCustomization({ storeNameText: "SHREE\n" }).storeNameText).toBe("SHREE\n");
  expect(getPrintedStoreName({ storeNameText: "A\nB\nC\nD" }, STORE)).toBe("A\nB\nC");
});

it("puts BIG BAZAR together on the third line of the printed label", () => {
  const labels = buildStickerLabels({ item: { sourceItemId: "a", productName: "Shirt", qty: 1 }, barcodeRows: [{ id: 1, barcode: "SC00001", code_type: "barcode" }], customization: typed });
  const html = buildBarcodeSheetPreviewHtml({ labels, customization: typed, storeName: STORE, qrSources: {} });
  expect(html.match(/class="store-name"[^>]*>([^<]*)</)?.[1]).toBe("Shree\nVenkateshwara\nBig Bazar");
  expect(html).toMatch(/\.store-name \{[^}]*white-space: pre-line/);
});

it("moves the printed label by Print Position: left and top push it, right and bottom push it back", () => {
  const labels = buildStickerLabels({ item: { sourceItemId: "a", productName: "Shirt", qty: 1 }, barcodeRows: [{ id: 1, barcode: "SC00001", code_type: "barcode" }], customization: {} });
  const html = (customization) => buildBarcodeSheetPreviewHtml({ labels, customization, storeName: STORE, qrSources: {} });
  expect(html({ printMarginLeftMm: 3, printMarginRightMm: 1, printMarginBottomMm: "2" })).toContain("left: 2mm; top: -2mm;");
  expect(html({})).not.toContain("position: relative; left:");
});
