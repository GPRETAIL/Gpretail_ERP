import { expect, it } from "vitest";
import matchLabelRows from "../utils/matchLabelRows";

const goods = (row) => `${row.name}|${row.size}|${row.price}`;
const match = (items, rows) => Object.fromEntries([...matchLabelRows(items, rows, goods, goods)].map(([key, labels]) => [key, labels.map((row) => row.barcode)]));
const shirt = { name: "Shirt", size: "M", price: 100 };

it("gives two lines of the same goods their own labels", () => {
  const items = [{ ...shirt, sourceItemId: 7 }, { ...shirt, sourceItemId: 8 }, { ...shirt, sourceItemId: "9:0" }, { ...shirt, sourceItemId: "9:1" }];
  const rows = [
    { ...shirt, barcode: "A1", direct_purchase_item_id: 7 },
    { ...shirt, barcode: "C1", direct_purchase_item_id: 9, jump_detail_index: 1 },
    { ...shirt, barcode: "A2", direct_purchase_item_id: 7, jump_detail_index: null },
  ];
  // Line 8 and the first size of line 9 have no labels yet, and do not show those of another line.
  expect(match(items, rows)).toEqual({ 7: ["A1", "A2"], "9:1": ["C1"] });
});

it("finds the labels of an inventory row, and those of a line that an edit replaced", () => {
  expect(match([{ ...shirt, sourceItemId: 3, inventoryItemId: 3 }], [{ ...shirt, barcode: "B1", inventory_item_id: 3 }])).toEqual({ 3: ["B1"] });
  expect(match([{ ...shirt, sourceItemId: 20 }], [{ ...shirt, barcode: "A1", direct_purchase_item_id: 7 }])).toEqual({ 20: ["A1"] });
});
