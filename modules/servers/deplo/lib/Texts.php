<?php

namespace Deplo\Whmcs;

/** What the customer reads. Staff read English. */
final class Texts
{
    private const LOCALES = [
        'english' => 'en', 'italian' => 'it', 'spanish' => 'es', 'german' => 'de', 'french' => 'fr', 'portuguese-br' => 'pt-BR',
    ];

    public const ALL = [
        'en' => [
            'status' => 'Status',
            'address' => 'Address',
            'ip' => 'IP address',
            'open' => 'Open your panel',
            'provisioning' => 'In preparation',
            'active' => 'Active',
            'suspended' => 'Suspended',
            'closing' => 'Closing',
            'deleted' => 'Closed',
            'failed' => 'Creation failed',
            'about_provisioning' => 'We are preparing your service. It takes a few minutes.',
            'about_suspended' => 'Your service is suspended. Your data is safe.',
            'about_failed' => 'We could not prepare your service. Please contact us.',
            'state_unknown' => 'We cannot show the state of your service right now. Please try again in a few minutes.',
            'enter_not_ready' => 'Your service is still being prepared. Please try again in a few minutes.',
            'enter_closed' => 'This service is closed.',
            'enter_failed' => 'We cannot open your panel right now. Please try again in a few minutes, or contact us.',
            'email_subject' => 'Choose your password',
            'email_open' => 'Hello, open this link to choose your password and enter your service:',
            'email_once' => 'The link works only once. If it has expired, ask us for a new one.',
        ],
        'it' => [
            'status' => 'Stato',
            'address' => 'Indirizzo',
            'ip' => 'Indirizzo IP',
            'open' => 'Apri il tuo pannello',
            'provisioning' => 'In preparazione',
            'active' => 'Attivo',
            'suspended' => 'Sospeso',
            'closing' => 'In chiusura',
            'deleted' => 'Chiuso',
            'failed' => 'Creazione non riuscita',
            'about_provisioning' => 'Stiamo preparando il tuo servizio. Ci vuole qualche minuto.',
            'about_suspended' => 'Il tuo servizio è sospeso. I tuoi dati sono al sicuro.',
            'about_failed' => 'Non siamo riusciti a preparare il tuo servizio. Contattaci.',
            'state_unknown' => 'Ora non possiamo mostrare lo stato del tuo servizio. Riprova tra qualche minuto.',
            'enter_not_ready' => 'Il tuo servizio è ancora in preparazione. Riprova tra qualche minuto.',
            'enter_closed' => 'Questo servizio è chiuso.',
            'enter_failed' => 'Ora non possiamo aprire il tuo pannello. Riprova tra qualche minuto o contattaci.',
            'email_subject' => 'Scegli la tua password',
            'email_open' => 'Ciao, apri questo link per scegliere la tua password ed entrare nel tuo servizio:',
            'email_once' => 'Il link funziona una volta sola. Se è scaduto, chiedicene uno nuovo.',
        ],
        'es' => [
            'status' => 'Estado',
            'address' => 'Dirección',
            'ip' => 'Dirección IP',
            'open' => 'Abrir tu panel',
            'provisioning' => 'En preparación',
            'active' => 'Activo',
            'suspended' => 'Suspendido',
            'closing' => 'Cerrándose',
            'deleted' => 'Cerrado',
            'failed' => 'No se pudo crear',
            'about_provisioning' => 'Estamos preparando tu servicio. Tarda unos minutos.',
            'about_suspended' => 'Tu servicio está suspendido. Tus datos están a salvo.',
            'about_failed' => 'No hemos podido preparar tu servicio. Ponte en contacto con nosotros.',
            'state_unknown' => 'Ahora no podemos mostrar el estado de tu servicio. Vuelve a intentarlo en unos minutos.',
            'enter_not_ready' => 'Tu servicio todavía se está preparando. Vuelve a intentarlo en unos minutos.',
            'enter_closed' => 'Este servicio está cerrado.',
            'enter_failed' => 'Ahora no podemos abrir tu panel. Vuelve a intentarlo en unos minutos o ponte en contacto con nosotros.',
            'email_subject' => 'Elige tu contraseña',
            'email_open' => 'Hola, abre este enlace para elegir tu contraseña y entrar en tu servicio:',
            'email_once' => 'El enlace funciona una sola vez. Si ha caducado, pídenos uno nuevo.',
        ],
        'de' => [
            'status' => 'Status',
            'address' => 'Adresse',
            'ip' => 'IP-Adresse',
            'open' => 'Panel öffnen',
            'provisioning' => 'In Vorbereitung',
            'active' => 'Aktiv',
            'suspended' => 'Gesperrt',
            'closing' => 'Wird beendet',
            'deleted' => 'Beendet',
            'failed' => 'Einrichtung fehlgeschlagen',
            'about_provisioning' => 'Wir bereiten Ihren Dienst vor. Das dauert einige Minuten.',
            'about_suspended' => 'Ihr Dienst ist gesperrt. Ihre Daten sind sicher.',
            'about_failed' => 'Wir konnten Ihren Dienst nicht einrichten. Bitte kontaktieren Sie uns.',
            'state_unknown' => 'Wir können den Status Ihres Dienstes gerade nicht anzeigen. Bitte versuchen Sie es in einigen Minuten erneut.',
            'enter_not_ready' => 'Ihr Dienst wird noch vorbereitet. Bitte versuchen Sie es in einigen Minuten erneut.',
            'enter_closed' => 'Dieser Dienst ist beendet.',
            'enter_failed' => 'Wir können Ihr Panel gerade nicht öffnen. Bitte versuchen Sie es in einigen Minuten erneut oder kontaktieren Sie uns.',
            'email_subject' => 'Wählen Sie Ihr Passwort',
            'email_open' => 'Guten Tag, öffnen Sie diesen Link, um Ihr Passwort zu wählen und Ihren Dienst zu nutzen:',
            'email_once' => 'Der Link funktioniert nur einmal. Wenn er abgelaufen ist, fordern Sie bei uns einen neuen an.',
        ],
        'fr' => [
            'status' => 'État',
            'address' => 'Adresse',
            'ip' => 'Adresse IP',
            'open' => 'Ouvrir votre panneau',
            'provisioning' => 'En préparation',
            'active' => 'Actif',
            'suspended' => 'Suspendu',
            'closing' => 'En cours de fermeture',
            'deleted' => 'Fermé',
            'failed' => 'Échec de la création',
            'about_provisioning' => 'Nous préparons votre service. Cela prend quelques minutes.',
            'about_suspended' => 'Votre service est suspendu. Vos données sont en sécurité.',
            'about_failed' => 'Nous n’avons pas pu préparer votre service. Contactez-nous.',
            'state_unknown' => 'Nous ne pouvons pas afficher l’état de votre service pour le moment. Réessayez dans quelques minutes.',
            'enter_not_ready' => 'Votre service est encore en préparation. Réessayez dans quelques minutes.',
            'enter_closed' => 'Ce service est fermé.',
            'enter_failed' => 'Nous ne pouvons pas ouvrir votre panneau pour le moment. Réessayez dans quelques minutes ou contactez-nous.',
            'email_subject' => 'Choisissez votre mot de passe',
            'email_open' => 'Bonjour, ouvrez ce lien pour choisir votre mot de passe et accéder à votre service :',
            'email_once' => 'Le lien ne fonctionne qu’une seule fois. S’il a expiré, demandez-nous-en un nouveau.',
        ],
        'pt-BR' => [
            'status' => 'Status',
            'address' => 'Endereço',
            'ip' => 'Endereço IP',
            'open' => 'Abrir seu painel',
            'provisioning' => 'Em preparação',
            'active' => 'Ativo',
            'suspended' => 'Suspenso',
            'closing' => 'Encerrando',
            'deleted' => 'Encerrado',
            'failed' => 'Falha na criação',
            'about_provisioning' => 'Estamos preparando seu serviço. Isso leva alguns minutos.',
            'about_suspended' => 'Seu serviço está suspenso. Seus dados estão seguros.',
            'about_failed' => 'Não conseguimos preparar seu serviço. Fale conosco.',
            'state_unknown' => 'Não podemos mostrar o status do seu serviço agora. Tente de novo em alguns minutos.',
            'enter_not_ready' => 'Seu serviço ainda está sendo preparado. Tente de novo em alguns minutos.',
            'enter_closed' => 'Este serviço está encerrado.',
            'enter_failed' => 'Não podemos abrir seu painel agora. Tente de novo em alguns minutos ou fale conosco.',
            'email_subject' => 'Escolha sua senha',
            'email_open' => 'Olá, abra este link para escolher sua senha e entrar no seu serviço:',
            'email_once' => 'O link funciona só uma vez. Se ele expirou, peça um novo para nós.',
        ],
    ];

    /** @param ?string $language as WHMCS writes it, for example "italian" */
    public static function locale(?string $language): ?string
    {
        return self::LOCALES[strtolower((string) $language)] ?? null;
    }

    /** A client who never chose a language has none in WHMCS, and reads the one of the site. */
    public static function language(?string $chosen): string
    {
        return $chosen ?: (string) (localAPI('GetConfigurationValue', ['setting' => 'Language'])['value'] ?? '');
    }

    /** A page follows the language the visitor chose, like the rest of WHMCS; without one, the profile. */
    public static function page(?string $profile): array
    {
        return self::for(($_SESSION['Language'] ?? '') ?: $profile);
    }

    public static function for(?string $language): array
    {
        return self::ALL[self::locale(self::language($language)) ?? 'en'];
    }
}
