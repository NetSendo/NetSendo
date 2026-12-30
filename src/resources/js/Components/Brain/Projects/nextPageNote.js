/**
 * A message for the page that opens next, shown once. In the props of the page it would come back
 * with every change of the address.
 */
let note = "";

export const leaveNote = (message) => {
    note = message;
};

/** The message left for this page, or an empty text. */
export const takeNote = () => {
    const message = note;
    note = "";

    return message;
};
