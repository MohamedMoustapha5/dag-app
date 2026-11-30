export type ModeSession = 'PRESENTIEL' | 'EN_LIGNE' | 'LES_DEUX';

const LIBELLES_MODE_SESSION: Record<ModeSession, string> = {
    PRESENTIEL: 'Présentiel',
    EN_LIGNE: 'En ligne',
    LES_DEUX: 'Présentiel et en ligne',
};

export function libelleModeSession(mode: ModeSession): string {
    return LIBELLES_MODE_SESSION[mode];
}
