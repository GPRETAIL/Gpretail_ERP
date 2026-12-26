import { afterEach, expect, it, vi } from "vitest";
import { printWarehouseBarcodeLabels } from "@/features/warehouse/barcodes/BarcodeGeneration";
import { DEFAULT_WAREHOUSE_BARCODE_CUSTOMIZATION } from "@/features/warehouse/barcodes/utils/barcodeCustomisation";

afterEach(() => { document.body.innerHTML = ""; vi.restoreAllMocks(); });

// The installed app and the browser block a window that opens after the QR pictures are made.
it("prints the stickers from the page itself and never opens a window", async () => {
  const open = vi.spyOn(window, "open").mockReturnValue(null);
  const print = vi.fn();
  const add = document.body.appendChild.bind(document.body);
  vi.spyOn(document.body, "appendChild").mockImplementation((node) => {
    const added = add(node);
    if (node.tagName === "IFRAME") { node.contentWindow.print = print; node.contentWindow.focus = () => {}; }
    return added;
  });

  const label = { key: "a", codeType: "barcode", codeValue: "SS00101", barcode: "SS00101", productName: "BABA SHUT", mrp: 140, finalPrice: 140 };
  const result = await printWarehouseBarcodeLabels({ labels: [label], qrSources: {}, customization: { ...DEFAULT_WAREHOUSE_BARCODE_CUSTOMIZATION, printMode: "browser" }, storeName: "Shop", queuePrintHtml: vi.fn(), jobName: "t" });

  expect(result).toEqual({ ok: true, message: null });
  expect(open).not.toHaveBeenCalled();
  expect(print).toHaveBeenCalledTimes(1);
  expect(document.querySelector("iframe").contentDocument.body.textContent).toContain("SS00101");
});
