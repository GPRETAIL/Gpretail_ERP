// The support server that technicians connect through. Public settings, not secrets: the key only lets the remote app
// recognise the server. They must match deploy/remote-support in the Admin project.
export const SUPPORT_SERVER = "remote.gpsoftware.in";
export const SUPPORT_KEY = "z75SamE4hzzLG447isRu3UqnK7GKFBaKFXcb9fK37Es=";

export const AGENT_URL = "/downloads/Vynerix%20Remote%20Tool.exe";
// The Windows app reads its server from its own file name, without being installed. Under any other name it registers on
// the public RustDesk server and the technician gets "ID does not exist". The last comma keeps the "(1)" that browsers
// add to a second download out of the key.
export const AGENT_FILE_NAME = `Vynerix Remote Tool-host=${SUPPORT_SERVER},key=${SUPPORT_KEY},.exe`;

// The remote app groups an ID in threes from the right, so the first group has 1 to 3 digits ("1 711 114 227").
const CLIENT_ID = /(?:\bID[:\s=]*|(?<!\w))(\d{1,3}(?:[ \u00a0-]\d{3}){2,}|\d{9,16})(?!\w)/i;
const PASSWORD = /(?:password|pw|pass)[:\s=]*([a-zA-Z0-9]{4,16})/i;

/** The client ID and temporary password in a pasted text; a part that is not there is "". */
export function parseSupportDetails(raw) {
  const text = String(raw || "").trim();
  const id = text.match(CLIENT_ID);
  const rest = id ? text.replace(id[0], "").trim() : text;
  const password = rest.match(PASSWORD)?.[1] || rest.split(/[\s,;|]+/)[0];
  return {
    clientId: id ? id[1].replace(/[\s\u00a0-]+/g, " ") : "",
    password: /^[a-zA-Z0-9]{4,16}$/.test(password) ? password : "",
  };
}
