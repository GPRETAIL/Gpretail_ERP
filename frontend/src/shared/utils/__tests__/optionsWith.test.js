import { expect, it } from "vitest";
import optionsWith from "../optionsWith";

const CITIES = [{ value: "1", label: "Salem" }, { value: "2", label: "Old town", off: true }];
const labels = (value) => optionsWith(CITIES, value).map((option) => option.label);

it("leaves out a switched off choice unless it is the one chosen, and keeps a typed name", () => {
  expect(labels("")).toEqual(["Salem"]);
  expect(labels(2)).toEqual(["Salem", "Old town"]);
  expect(labels("Erode")).toEqual(["Salem", "Erode"]);
  expect(labels("99")).toEqual(["Salem"]); // a number is never shown as a name
});
