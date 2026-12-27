const TEXTS = {
    sent: 'An invitation to choose a password was sent.',
    simulated: 'No invitation was sent, because email is not switched on yet. Send it later from the page of this person.',
    failed: 'The invitation could not be sent. Try again from the page of this person.',
    client: 'Clients get no invitation. They ask for a sign-in link on the sign-in page.',
};

export const invitationText = (result) => TEXTS[result] || '';
