import './bootstrap';

import Alpine from 'alpinejs';
import promptBankEditor from './onboarding-bank';

window.Alpine = Alpine;
Alpine.data('promptBankEditor', promptBankEditor);

Alpine.start();
