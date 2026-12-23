import { describe, expect, it } from "vitest";
import { AGENT_FILE_NAME, SUPPORT_KEY, SUPPORT_SERVER, parseSupportDetails } from "@/features/settings/utils/remoteSupportClient";

// How the remote app reads its file name (custom_server.rs, 1.5.0).
const readName = (file) => {
  const name = file.replace(/\.exe$/i, "");
  const parts = name.slice(name.toLowerCase().indexOf("host=")).split(",");
  const value = (field) => parts.find((p) => p.toLowerCase().startsWith(field))?.slice(field.length);
  return { host: value("host="), key: value("key=") };
};

describe("remote support client", () => {
  it.each([
    ["1 711 114 227", "1 711 114 227", ""],
    ["1711114227", "1711114227", ""],
    ["123 456 789", "123 456 789", ""],
    ["12 345 678", "12 345 678", ""],
    ["1 711 114 227 ab12cd", "1 711 114 227", "ab12cd"],
    ["ID\n1 711 114 227\nOne-time password\nab12cd", "1 711 114 227", "ab12cd"],
    ["Your ID: 413-593-273 Password: ab12cd", "413 593 273", "ab12cd"],
    ["ab12cd", "", "ab12cd"],
    ["482913", "", "482913"],
    ["", "", ""],
  ])("reads %j", (text, clientId, password) => {
    expect(parseSupportDetails(text)).toEqual({ clientId, password });
  });

  it("names the download so the app uses the support server, also on a second download", () => {
    const expected = { host: SUPPORT_SERVER, key: SUPPORT_KEY };
    expect(readName(AGENT_FILE_NAME)).toEqual(expected);
    expect(readName(AGENT_FILE_NAME.replace(".exe", " (1).exe"))).toEqual(expected);
    expect(AGENT_FILE_NAME).not.toMatch(/[\\/:*?"<>|]/);
  });
});
