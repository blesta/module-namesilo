<?php

/**
 * Namesilo Module
 *
 * @package blesta
 * @subpackage blesta.components.modules.namesilo
 * @copyright Copyright (c) 2010, Phillips Data, Inc.
 * @link http://www.blesta.com/ Blesta
 * @copyright Copyright (c) 2015-2018, NETLINK IT SERVICES
 * @link http://www.netlink.ie/ NETLINK
 */
class Namesilo extends RegistrarModule
{
    /**
     * @var array Default Namesilo nameservers
     */
    private $nameservers = [
        'ns1.dnsowl.com',
        'ns2.dnsowl.com',
        'ns3.dnsowl.com'
    ];

    /**
     * @var array Namesilo response codes
     */
    private static $codes;

    /**
     * @var string Default module view path
     */
    private static $defaultModuleView;

    /**
     * @var \NamesiloApi An instance of the Namesilo API
     */
    private $api;

    /**
     * @var \Blesta\Core\ServiceProviders\Logger An instance of the logger service provider
     */
    public $logger;

    /**
     * Initializes the module
     */
    public function __construct()
    {
        // Load config.json
        $this->loadConfig(__DIR__ . DS . 'config.json');

        // Load models required by this module
        Loader::loadModels($this, ['PluginManager']);

        // Load components required by this module
        Loader::loadComponents($this, ['Input', 'Record']);

        // Load the language required by this module
        Language::loadLang('namesilo', null, __DIR__ . DS . 'language' . DS);

        // Load configuration
        Configure::load('namesilo', __DIR__ . DS . 'config' . DS);

        // Get Namesilo response codes
        self::$codes = Configure::get('Namesilo.status.codes');

        // Set default module view
        self::$defaultModuleView = 'components' . DS . 'modules' . DS . 'namesilo' . DS;
    }

    /**
     * Performs any necessary bootstraping actions. Sets Input errors on
     * failure, preventing the module from being added.
     *
     * @return array A numerically indexed array of meta data containing:
     *
     *  - key The key for this meta field
     *  - value The value for this key
     *  - encrypted Whether or not this field should be encrypted (default 0, not encrypted)
     */
    public function install()
    {
        $this->addCronTasks($this->getCronTasks());
    }

    /**
     * Performs migration of data from $current_version (the current installed version)
     * to the given file set version. Sets Input errors on failure, preventing
     * the module from being upgraded.
     *
     * @param string $current_version The current installed version of this module
     */
    public function upgrade($current_version)
    {
        // Upgrade if possible
        if (version_compare($this->getVersion(), $current_version, '>')) {
            // Handle the upgrade, set errors using $this->Input->setErrors() if any errors encountered
            if (!isset($this->Record)) {
                Loader::loadComponents($this, ['Record']);
            }

            // Upgrade to 2.0.0
            if (version_compare($current_version, '2.0.0', '<')) {
                $rows = $this->getRows();
                foreach ($rows as $row) {
                    // Delete tld pricing
                    $this->Record->from('module_row_meta')
                        ->where('module_row_meta.module_row_id', '=', $row->id)
                        ->open()
                            ->where('module_row_meta.key', 'LIKE', 'tld_%_pricing')
                            ->orwhere('module_row_meta.key', '=', 'tld_packages_map')
                            ->orwhere('module_row_meta.key', '=', 'tld_packages_settings')
                        ->close()
                        ->delete();
                }
            }

            // Upgrade to 2.1.0
            if (version_compare($current_version, '2.1.0', '<')) {
                Cache::clearCache(
                    'tlds_prices',
                    Configure::get('Blesta.company_id') . DS . 'modules' . DS . 'namesilo' . DS
                );
            }
            // Upgrade if possible
            if (version_compare($current_version, '3.4.1', '<')) {
                $this->addCronTasks($this->getCronTasks());
            }
        }
    }
    /**
     * Performs any necessary cleanup actions
     *
     * @param int $module_id The ID of the module being uninstalled
     * @param boolean $last_instance True if $module_id is the last instance across
     *  all companies for this module, false otherwise
     */
    public function uninstall($module_id, $last_instance)
    {
        if (!isset($this->Record)) {
            Loader::loadComponents($this, ['Record']);
        }
        Loader::loadModels($this, ['CronTasks']);

        $cron_tasks = $this->getCronTasks();

        if ($last_instance) {
            // Remove the cron tasks
            foreach ($cron_tasks as $task) {
                $cron_task = $this->CronTasks->getByKey($task['key'], $task['dir'], $task['task_type']);
                if ($cron_task) {
                    $this->CronTasks->deleteTask($cron_task->id, $task['task_type'], $task['dir']);
                }
            }
        }

        // Remove individual cron task runs
        foreach ($cron_tasks as $task) {
            $cron_task_run = $this->CronTasks
                ->getTaskRunByKey($task['key'], $task['dir'], false, $task['task_type']);
            if ($cron_task_run) {
                $this->CronTasks->deleteTaskRun($cron_task_run->task_run_id);
            }
        }
    }


    /**
     * Runs the cron task identified by the key used to create the cron task
     *
     * @param string $key The key used to create the cron task
     * @see CronTasks::add()
     */
    public function cron($key)
    {
        if ($key == 'pull_contacts') {
            $this->synchronizeContacts();
        }
    }

    /**
     * Retrieves cron tasks available to this module along with their default values
     *
     * @return array A list of cron tasks
     */
    private function getCronTasks()
    {
        return [
            [
                'key' => 'pull_contacts',
                'task_type' => 'module',
                'dir' => 'namesilo',
                'name' => Language::_('Namesilo.getCronTasks.pull_contacts_name', true),
                'description' => Language::_('Namesilo.getCronTasks.pull_contacts_desc', true),
                'type' => 'interval',
                'type_value' => 10,
                'enabled' => 1
            ]
        ];
    }

    /**
     * Attempts to add new cron tasks for this module
     *
     * @param array $tasks A list of cron tasks to add
     */
    private function addCronTasks(array $tasks)
    {
        Loader::loadModels($this, ['CronTasks']);
        foreach ($tasks as $task) {
            $task_id = $this->CronTasks->add($task);

            if (!$task_id) {
                $cron_task = $this->CronTasks->getByKey($task['key'], $task['dir'], $task['task_type']);
                if ($cron_task) {
                    $task_id = $cron_task->id;
                }
            }

            if ($task_id) {
                $task_vars = ['enabled' => $task['enabled']];
                if ($task['type'] === 'time') {
                    $task_vars['time'] = $task['type_value'];
                } else {
                    $task_vars['interval'] = $task['type_value'];
                }

                $this->CronTasks->addTaskRun($task_id, $task_vars);
            }
        }
    }

    /**
     * Pulls in contacts from Namesilo and assigns them to the appropriate Blesta user
     *
     * @param stdClass $module_row The module row for which to pull in domain contacts
     * @param int $remaining_batch_slots The number of batch slots remaining
     * @return int The number of batch slots remaining
     */
    private function synchronizeContacts()
    {
        // Get all the namesilo module rows for this company
        $module_rows = $this->Record->from('module_rows')->
            select(['module_rows.*'])->
            innerJoin('modules', 'modules.id', '=', 'module_rows.module_id', false)->
            where('modules.company_id', '=', Configure::get('Blesta.company_id'))->
            where('modules.class', '=', 'namesilo')->
            fetchAll();

        $remaining_batch_slots = 100;
        foreach ($module_rows as $module_row) {
            $remaining_batch_slots = $this->synchronizeContactsForModuleRow($module_row, $remaining_batch_slots);
        }
    }

    /**
     * Pulls in contacts from Namesilo using the given module row and assigns
     * them to the appropriate blesta user
     *
     * @param stdClass $module_row The module row for which to pull in domain contacts
     * @param int $remaining_batch_slots The number of batch slots remaining
     * @param int $client_id Submit to only sync for the given client
     * @return int The number of batch slots remaining
     */
    private function synchronizeContactsForModuleRow($module_row, $remaining_batch_slots = null, $client_id = null, $additional_domains = [])
    {
        // Get all Namesilo services for the module row
        $record = $this->Record->from('services')->
            select(['services.*', 'service_fields.value' => 'domain'])->
            on('service_fields.key', '=', 'domain')->
            innerJoin('service_fields', 'service_fields.service_id', '=', 'services.id', false)->
            on('module_client_meta.key', '=', 'contacts')->
            on('module_client_meta.client_id', '=', 'services.client_id', false)->
            leftJoin('module_client_meta', 'module_client_meta.module_row_id', '=', 'services.module_row_id', false)->
            where('module_client_meta.value', '=', null)->
            where('services.module_row_id', '=', $module_row->id ?? null)->
            where('services.status', '=', 'active');

        // Filter client ID
        if ($client_id) {
            $record->where('services.client_id', '=', $client_id);
        }

        $services = $record->fetchAll();

        // Create a list of domains with their service and client ids
        $client_domains = [];
        foreach ($services as $service) {
            if (empty($client_domains[$service->client_id])) {
                $client_domains[$service->client_id] = [];
            }

            $client_domains[$service->client_id][] = $service->domain;
        }

        // Get a batch of 100 domains for which to fetch contacts
        $queued_client_domains = [];
        foreach ($client_domains as $client_id => $domains) {
            if (
                !is_null($remaining_batch_slots)
                && !empty($queued_client_domains)
                && (count($queued_client_domains) + count($domains)) > $remaining_batch_slots
            ) {
                break;
            }
            $remaining_batch_slots -= count($domains);

            $queued_client_domains[$client_id] = array_merge($domains, $additional_domains[$client_id] ?? []);
        }

        foreach ($additional_domains as $client_id => $additional_domain) {
            $queued_client_domains[$client_id] = array_merge($queued_client_domains[$client_id] ?? [], $additional_domain);
        }

        $this->synchronizeContactsForDomains($queued_client_domains, $module_row);

        return $remaining_batch_slots;
    }

    /**
     * Pulls in contacts from Namesilo and assigns them to the appropriate blesta user
     *
     * @param array $queued_client_domains A list clients their domains in the queue to pull in contacts
     * @param stdClass $module_row The module row for which to pull in domain contacts
     * @return int The number of batch slots remaining
     */
    private function synchronizeContactsForDomains($queued_client_domains, $module_row)
    {
        // Get the contact info for each domain
        $domains_api = $this->loadApiCommand('Domains', $module_row->id, true);
        $client_contacts = [];

        // Rows registering domains with the account's default contact must not hand that shared contact
        // to clients, or they could edit the registrant of every domain using it
        $row = isset($module_row->meta) ? $module_row : $this->getModuleRow($module_row->id);
        $skip_account_contact = ($row->meta->use_account_contact ?? 'false') == 'true';
        $account_contact_ids = [];
        foreach ($queued_client_domains as $client_id => $queued_domains) {
            foreach ($queued_domains as $queued_domain) {
                // Fetch domain info from Namesilo
                $domainInfo = $domains_api->getDomainInfo(['domain' => $queued_domain]);
                if ((self::$codes[$domainInfo->status()][1] ?? 'fail') == 'fail') {
                    $this->processResponse($this->api, $domainInfo);

                    continue;
                }

                // Get the contact ids from the domain
                $domain_response = $domainInfo->response(true);
                $contact_ids = $domain_response['contact_ids'];
                if (!isset($client_contacts[$client_id])) {
                    $client_contacts[$client_id] = [];
                }

                // Get the name for each contact from Namesilo
                foreach ($contact_ids as $contact_id) {
                    if (array_key_exists($contact_id, $client_contacts[$client_id])
                        || isset($account_contact_ids[$contact_id])
                    ) {
                        continue;
                    }

                    $contactsInfo = $domains_api->getContacts(['contact_id' => $contact_id]);
                    $this->processResponse($this->api, $contactsInfo);
                    if ((self::$codes[$contactsInfo->status()][1] ?? 'fail') == 'fail') {
                        continue;
                    }

                    $contact_response = $contactsInfo->response();
                    if ($skip_account_contact && ($contact_response->contact->default_profile ?? '0') == '1') {
                        $account_contact_ids[$contact_id] = true;
                        continue;
                    }

                    $client_contacts[$client_id][$contact_id] = $contact_response->contact->first_name
                        . ' ' . $contact_response->contact->last_name;
                }
            }
        }

        // For each client store a mapping of namesilo contact ids to names
        foreach ($client_contacts as $contact_client_id => $contacts) {
            // A registration sync covers only the new domains, not the client's full portfolio.
            $existing = $this->Record->select(['value'])->from('module_client_meta')->
                where('module_id', '=', $module_row->module_id)->
                where('module_row_id', '=', $module_row->id)->
                where('client_id', '=', $contact_client_id)->
                where('key', '=', 'contacts')->fetch();
            $stored_contacts = $existing ? json_decode($existing->value, true) : [];
            $contacts = array_replace(is_array($stored_contacts) ? $stored_contacts : [], $contacts);
            foreach ($account_contact_ids as $account_contact_id => $unused) {
                unset($contacts[$account_contact_id]);
            }
            $this->Record->duplicate('module_id', '=', $module_row->module_id)->
                duplicate('module_row_id', '=', $module_row->id)->
                duplicate('client_id', '=', $contact_client_id)->
                duplicate('key', '=', 'contacts')->
                duplicate('value', '=', json_encode($contacts))->
                insert(
                    'module_client_meta',
                    [
                        'module_id' => $module_row->module_id,
                        'module_row_id' => $module_row->id,
                        'client_id' => $contact_client_id,
                        'key' => 'contacts',
                        'value' => json_encode($contacts)
                    ]
                );
        }
    }

    /**
     * Gets a list of name server data associated with a domain
     *
     * @param string $domain The domain to lookup
     * @param int $module_row_id The ID of the module row to fetch for the current module
     * @return array A list of name servers, each with the following fields:
     *
     *  - url The URL of the name server
     *  - ips A list of IPs for the name server
     */
    public function getDomainNameServers($domain, $module_row_id = null)
    {
        $row = $this->getModuleRow($module_row_id);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        $dns = new NamesiloDomainsDns($api);

        $response = $dns->getList(['domain' => $domain]);
        $this->processResponse($api, $response);
        $result = $response->response();

        $nameservers = [];
        if (isset($result->nameservers)) {
            foreach ($result->nameservers->nameserver as $ns) {
                $nameservers[] = [
                    'url' => trim($ns),
                    'ips' => [gethostbyname(trim($ns))]
                ];
            }
        }

        return $nameservers;
    }

    /**
     * Assign new name servers to a domain
     *
     * @param string $domain The domain for which to assign new name servers
     * @param int|null $module_row_id The ID of the module row to fetch for the current module
     * @param array $vars A list of name servers to assign (e.g. [ns1, ns2])
     * @return bool True if the name servers were successfully updated, false otherwise
     */
    public function setDomainNameservers($domain, $module_row_id = null, array $vars = [])
    {
        $row = $this->getModuleRow($module_row_id);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        $dns = new NamesiloDomainsDns($api);

        $args = [];
        $i = 1;
        foreach ($vars as $ns) {
            $args['ns' . $i] = $ns;
            $i++;
        }

        $args['domain'] = $domain;

        $response = $dns->setCustom($args);
        $this->processResponse($api, $response);

        return self::$codes[$response->status()][1] == 'success';
    }

    /**
     * Attempts to validate service info. This is the top-level error checking method. Sets Input errors on failure.
     *
     * @param stdClass $package A stdClass object representing the selected package
     * @param array $vars An array of user supplied info to satisfy the request
     * @return bool True if the service validates, false otherwise. Sets Input errors when false.
     */
    public function validateService($package, array $vars = null)
    {
        $rules = [];

        // Transfers (EPP Code)
        if (isset($vars['transfer']) && ($vars['transfer'] == '1' || $vars['transfer'] == true)) {
            $rule = [
                'auth' => [
                    'empty' => [
                        'rule' => ['isEmpty'],
                        'negate' => true,
                        'message' => Language::_('Namesilo.!error.epp.empty', true),
                        'post_format' => 'trim'
                    ]
                ],
            ];
            $rules = array_merge($rules, $rule);
        }

        // .us fields
        if (isset($vars['usnc']) || isset($vars['usap'])) {
            $rule = [
                'usnc' => [
                    'empty' => [
                        'rule' => ['isEmpty'],
                        'negate' => true,
                        'message' => Language::_('Namesilo.!error.US.RegistrantNexus.empty', true),
                        'post_format' => 'trim',
                        'final' => true
                    ],
                    'valid' => [
                        'rule' => ['array_key_exists', Configure::get('Namesilo.domain_fields.us')['usnc']['options']],
                        'message' => Language::_('Namesilo.!error.US.RegistrantNexus.invalid', true)
                    ]
                ],
                'usap' => [
                    'empty' => [
                        'rule' => ['isEmpty'],
                        'negate' => true,
                        'message' => Language::_('Namesilo.!error.US.RegistrantPurpose.empty', true),
                        'post_format' => 'trim',
                        'final' => true
                    ],
                    'valid' => [
                        'rule' => ['array_key_exists', Configure::get('Namesilo.domain_fields.us')['usap']['options']],
                        'message' => Language::_('Namesilo.!error.US.RegistrantPurpose.invalid', true)
                    ]
                ],
            ];
            $rules = array_merge($rules, $rule);
        }

        // .ca fields
        if (isset($vars['calf']) || isset($vars['cawd']) || isset($vars['caln'])) {
            $rule = [
                'calf' => [
                    'empty' => [
                        'rule' => ['isEmpty'],
                        'negate' => true,
                        'message' => Language::_('Namesilo.!error.CA.CIRALegalType.empty', true),
                        'post_format' => 'trim',
                        'final' => true
                    ],
                    'valid' => [
                        'rule' => ['array_key_exists', Configure::get('Namesilo.domain_fields.ca')['calf']['options']],
                        'message' => Language::_('Namesilo.!error.CA.CIRALegalType.invalid', true)
                    ],
                    'other' => [
                        'rule' => ['matches', '/^OTHER$/'],
                        'negate' => true,
                        'message' => Language::_('Namesilo.!error.CA.CIRALegalType.other', true)
                    ]
                ],
                'cawd' => [
                    'empty' => [
                        'rule' => ['isEmpty'],
                        'negate' => true,
                        'message' => Language::_('Namesilo.!error.CA.CIRAWhoisDisplay.empty', true),
                        'post_format' => 'trim',
                        'final' => true
                    ],
                    'valid' => [
                        'rule' => ['array_key_exists', Configure::get('Namesilo.domain_fields.ca')['cawd']['options']],
                        'message' => Language::_('Namesilo.!error.CA.CIRAWhoisDisplay.invalid', true)
                    ]
                ],
                'caln' => [
                    'empty' => [
                        'rule' => ['isEmpty'],
                        'negate' => true,
                        'message' => Language::_('Namesilo.!error.CA.CIRALanguage.empty', true),
                        'post_format' => 'trim',
                        'final' => true
                    ],
                    'valid' => [
                        'rule' => ['array_key_exists', Configure::get('Namesilo.domain_fields.ca')['caln']['options']],
                        'message' => Language::_('Namesilo.!error.CA.CIRALanguage.invalid', true)
                    ]
                ],
            ];
            $rules = array_merge($rules, $rule);
        }

        // .eu fields
        if (isset($vars['eucs'])) {
            $rule = [
                'eucs' => [
                    'empty' => [
                        'rule' => ['isEmpty'],
                        'negate' => true,
                        'message' => Language::_('Namesilo.!error.EU.EUCountryOfCitizenship.empty', true),
                        'post_format' => 'trim',
                        'final' => true
                    ],
                    'valid' => [
                        'rule' => [
                            'array_key_exists',
                            Configure::get('Namesilo.domain_fields.eu')['eucs']['options']
                        ],
                        'message' => Language::_('Namesilo.!error.EU.EUCountryOfCitizenship.invalid', true)
                    ]
                ],
            ];
            $rules = array_merge($rules, $rule);
        }

        if (isset($rules) && count($rules) > 0) {
            $this->Input->setRules($rules);

            return $this->Input->validates($vars);
        }

        return true;
    }

    /**
     * Adds the service to the remote server. Sets Input errors on failure,
     * preventing the service from being added.
     *
     * @param stdClass $package A stdClass object representing the selected package
     * @param array $vars An array of user supplied info to satisfy the request
     * @param stdClass $parent_package A stdClass object representing the parent service's selected package
     *  (if the current service is an addon service)
     * @param stdClass $parent_service A stdClass object representing the parent service of the service being added
     *  (if the current service is an addon service and parent service has already been provisioned)
     * @param string $status The status of the service being added. These include:
     *
     *  - active
     *  - canceled
     *  - pending
     *  - suspended
     * @return array A numerically indexed array of meta fields to be stored for this service containing:
     *
     *  - key The key for this meta field
     *  - value The value for this key
     *  - encrypted Whether or not this field should be encrypted (default 0, not encrypted)
     * @see Module::getModule()
     * @see Module::getModuleRow()
     */
    public function addService(
        $package,
        array $vars = null,
        $parent_package = null,
        $parent_service = null,
        $status = 'pending'
    ) {
        $row = $this->getModuleRow();
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');

        #
        # TODO: Handle validation checks
        # TODO: Fix nameservers
        #

        if (isset($vars['domain'])) {
            $tld = $this->getTld($vars['domain'], $row);
            $vars['domain'] = trim($vars['domain']);
        }

        $input_fields = array_merge(
            Configure::get('Namesilo.domain_fields'),
            (array) Configure::get('Namesilo.domain_fields' . $tld),
            (array) Configure::get('Namesilo.nameserver_fields'),
            (array) Configure::get('Namesilo.transfer_fields'),
            ['years' => true, 'transfer' => $vars['transfer'] ?? 1, 'private' => 0]
        );

        // Set the whois privacy field based on the config option
        if (isset($vars['configoptions']['id_protection'])) {
            $vars['private'] = $vars['configoptions']['id_protection'];
        }

        // .ca and .us domains can't have traditional whois privacy
        if ($tld == '.ca' || $tld == '.us') {
            unset($input_fields['private']);
        }

        if (isset($vars['use_module']) && $vars['use_module'] == 'true') {
            if ($package->meta->type == 'domain') {
                $vars['years'] = 1;

                foreach ($package->pricing as $pricing) {
                    if ($pricing->id == $vars['pricing_id']) {
                        $vars['years'] = $pricing->term;
                        break;
                    }
                }

                if (!isset($this->ModuleClientMeta)) {
                    Loader::loadModels($this, ['ModuleClientMeta']);
                }

                $whois_fields = Configure::get('Namesilo.whois_fields');

                // Set all whois info from client ($vars['client_id'])
                if (!isset($this->Clients)) {
                    Loader::loadModels($this, ['Clients']);
                }
                if (!isset($this->Contacts)) {
                    Loader::loadModels($this, ['Contacts']);
                }
                $client = $this->Clients->get($vars['client_id']);

                if ($client) {
                    $contact_numbers = $this->Contacts->getNumbers($client->contact_id);
                }

                // When registering with the NameSilo account's default contact, don't fill in (or
                // send) WHOIS contact fields; NameSilo will use the account's default contact profile
                // when none of the required fields are provided. .ca domains always require their own
                // special contact, so this setting never applies to them.
                $use_account_contact = $tld != '.ca'
                    && ($row->meta->use_account_contact ?? 'false') == 'true';

                if (!$use_account_contact) {
                    foreach ($whois_fields as $key => $value) {
                        $input_fields[$value['rp']] = true;
                        if (strpos($key, 'phone') !== false) {
                            $vars[$value['rp']] = $this->formatPhone(
                                isset($contact_numbers[0]) ? $contact_numbers[0]->number : null,
                                $client->country
                            );
                        } elseif ($key == 'state') {
                            $vars[$value['rp']] = $this->formatState($client->state, $client->country);
                        } else {
                            $vars[$value['rp']] =
                                (isset($value['lp']) && !empty($value['lp'])) ? $client->{$value['lp']} : 'NA';
                        }
                    }
                }

                $fields = array_intersect_key($vars, $input_fields);

                // A default contact chosen for the client is always used, even when registering with the
                // account's default contact; only clients without one get the account's contact
                $default_meta = $this->ModuleClientMeta->get(
                    $vars['client_id'],
                    'default_contact_id',
                    $row->module_id,
                    $row->id
                );

                if (isset($default_meta->value) && $default_meta->value !== '') {
                    $fields['contact_id'] = $default_meta->value;
                    $use_account_contact = false;
                }
                if (!empty($row->meta->portfolio)) {
                    $fields['portfolio'] = $row->meta->portfolio;
                }
                if (!empty($row->meta->payment_id)) {
                    $fields['payment_id'] = $row->meta->payment_id;
                }

                // Turn on auto-renew for new registrations/transfers, if configured
                if (($row->meta->auto_renew_new ?? 'false') == 'true') {
                    $fields['auto_renew'] = 1;
                }

                // for .ca domains we need to create a special contact to use. $created_contact_id
                // tracks only that contact (never the client's default contact_id set above) so
                // cleanup below never deletes a contact this order didn't create.
                $domains = new NamesiloDomains($api);
                $created_contact_id = null;

                if ($tld == '.ca') {
                    // pass fields to make sure special values come through
                    $response = $domains->addContacts($fields);
                    $this->processResponse($api, $response);
                    if ($this->Input->errors()) {
                        return;
                    }
                    $created_contact_id = $response->response()->contact_id;
                    $fields['contact_id'] = $created_contact_id;
                }

                // Validate if the provided term is valid
                if (!$this->isValidTerm($tld, $fields['years'] ?? 1, !empty($vars['auth']))) {
                    $this->Input->setErrors(
                        ['term' => ['invalid' => Language::_('Namesilo.!error.invalid_term', true)]]
                    );

                    if ($created_contact_id) {
                        $domains->deleteContacts(['contact_id' => $created_contact_id]);
                    }

                    return;
                }

                // Handle transfer
                if (isset($vars['auth']) && $vars['auth']) {
                    // Check if the domain is available for transfer
                    $transfer_check = $this->getTransferAvailability([$vars['domain']], $row->id, true)[0];
                    if (!$transfer_check['available'] || $transfer_check['premium']) {
                        if ($transfer_check['premium']) {
                            $this->Input->setErrors(
                                ['availability' => ['premium' => Language::_(
                                    'Namesilo.!error.premium_domain',
                                    true,
                                    $vars['domain']
                                )]]
                            );
                        } elseif (!$transfer_check['failed'] || !$this->Input->errors()) {
                            // A failed API request will have already set its own errors
                            $this->Input->setErrors(
                                ['domain' => ['transfer_unavailable' => Language::_(
                                    'Namesilo.!error.domain_not_transferable',
                                    true,
                                    $vars['domain'],
                                    $transfer_check['reason']
                                )]]
                            );
                        }

                        if ($created_contact_id) {
                            $domains->deleteContacts(['contact_id' => $created_contact_id]);
                        }

                        return;
                    }

                    $transfer = new NamesiloDomainsTransfer($api);
                    $response = $transfer->create($fields);
                    $this->processResponse($api, $response);

                    if ($this->Input->errors()) {
                        if ($created_contact_id) {
                            $domains->deleteContacts(['contact_id' => $created_contact_id]);
                        }

                        return;
                    }
                } else {
                    // Check if the domain is available for registration
                    if (!$this->checkAvailability($vars['domain'], $row->id)) {
                        $this->Input->setErrors(
                            ['domain' => ['invalid' => Language::_('Namesilo.!error.domain_unavailable', true)]]
                        );

                        if ($created_contact_id) {
                            $domains->deleteContacts(['contact_id' => $created_contact_id]);
                        }

                        return;
                    }

                    // Handle registration
                    $response = $domains->create($fields);
                    $this->processResponse($api, $response);

                    $registered = !$this->Input->errors();

                    if (!$registered) {
                        // if namesilo is running a promotion on registrations we have to work around their system if
                        // we are doing a multi-year registration
                        $error = 'Invalid number of years, or no years provided.';
                        if (reset($this->Input->errors()['errors']) === $error) {
                            // unset the errors since we are working around it
                            $this->Input->setErrors([]);

                            // set the registration length to 1 year and save the remainder for an extension
                            $total_years = $fields['years'];
                            $fields['years'] = 1;
                            $response = $domains->create($fields);
                            $this->processResponse($api, $response);

                            if (!$this->Input->errors()) {
                                // The domain is now registered. A failure to extend the remaining term
                                // below must not undo that, or abort the service, since the domain
                                // itself was registered successfully.
                                $registered = true;

                                $remaining_years = $total_years - 1;
                                if ($remaining_years > 0) {
                                    $fields['years'] = $remaining_years;
                                    $response = $domains->renew($fields);
                                    $this->processResponse($api, $response);

                                    if (($renew_errors = $this->Input->errors())) {
                                        // The domain is registered for 1 year only. Record that as an
                                        // explicit error in the module log, then clear the error so the
                                        // registered domain's service is not aborted because of it.
                                        // For domains in the Domains plugin package group, the plugin
                                        // re-reads the registrar expiration date when the service is
                                        // activated and moves its renew date to match.
                                        $this->log(
                                            'registerDomain multi-year workaround',
                                            serialize([
                                                'domain' => $vars['domain'],
                                                'years_requested' => $total_years,
                                                'years_registered' => 1,
                                                'years_not_extended' => $remaining_years,
                                                'errors' => $renew_errors
                                            ]),
                                            'output',
                                            false
                                        );
                                        $this->Input->setErrors([]);
                                    }
                                }
                            }
                        }

                        if (!$registered) {
                            if ($created_contact_id) {
                                $domains->deleteContacts(['contact_id' => $created_contact_id]);
                            }

                            return;
                        }
                    }

                    // Sync domain contacts for the current client. Skip it when the domain was registered
                    // with the account's default contact: that contact is shared by every domain using it,
                    // so it must not be listed (and editable) as one of this client's contacts. The domain
                    // is already registered, so the sync must not fail the order
                    if (!$use_account_contact) {
                        try {
                            $this->synchronizeContactsForModuleRow(
                                $row,
                                null,
                                $client->id,
                                [$client->id => [$vars['domain']]]
                            );
                        } catch (\Throwable $e) {
                            // The contact sync is best-effort
                        }
                        $this->Input->setErrors([]);
                    }
                }
            }
        }

        $meta = [];
        $fields = array_intersect_key($vars, $input_fields);
        foreach ($fields as $key => $value) {
            $meta[] = [
                'key' => $key,
                'value' => $value,
                'encrypted' => 0
            ];
        }

        return $meta;
    }

    /**
     * Edits the service on the remote server. Sets Input errors on failure,
     * preventing the service from being edited.
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $vars An array of user supplied info to satisfy the request
     * @param stdClass $parent_package A stdClass object representing the parent service's selected package
     *  (if the current service is an addon service)
     * @param stdClass $parent_service A stdClass object representing the parent service of the service being edited
     *  (if the current service is an addon service)
     * @return array A numerically indexed array of meta fields to be stored for this service containing:
     *
     *  - key The key for this meta field
     *  - value The value for this key
     *  - encrypted Whether or not this field should be encrypted (default 0, not encrypted)
     * @see Module::getModule()
     * @see Module::getModuleRow()
     */
    public function editService($package, $service, array $vars = [], $parent_package = null, $parent_service = null)
    {
        $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        $domains = new NamesiloDomains($api);

        // Manually renew the domain
        $renew = isset($vars['renew']) ? (int) $vars['renew'] : 0;
        if ($renew > 0 && $vars['use_module'] == 'true') {
            $this->renewService($package, $service, $parent_package, $parent_service, $renew);
            unset($vars['renew']);
        }

        // Handle whois privacy via config option
        $id_protection = $this->featureServiceEnabled('id_protection', $service);
        if (!$id_protection && isset($vars['configoptions']['id_protection'])) {
            $response = $domains->addPrivacy(['domain' => $this->getServiceDomain($service)]);
            $this->processResponse($api, $response);
        } elseif ($id_protection && !isset($vars['configoptions']['id_protection'])) {
            $response = $domains->removePrivacy(['domain' => $this->getServiceDomain($service)]);
            $this->processResponse($api, $response);
        }

        return null; // All this handled by admin/client tabs instead
    }

    /**
     * Cancels the service on the remote server. Sets Input errors on failure,
     * preventing the service from being canceled.
     */
    public function cancelService($package, $service, $parent_package = null, $parent_service = null)
    {
        $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');

        if ($package->meta->type == 'domain') {
            $fields = $this->serviceFieldsToObject($service->fields);

            $domains = new NamesiloDomains($api);
            $response = $domains->setAutoRenewal($fields->{'domain'}, false);
            $this->processResponse($api, $response);

            if ($this->Input->errors()) {
                return;
            }
        }

        return;
    }

    /**
     * Suspends the service on the remote server. Sets Input errors on failure,
     * preventing the service from being suspended.
     */
    public function suspendService($package, $service, $parent_package = null, $parent_service = null)
    {
        $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');

        if ($package->meta->type == 'domain') {
            $fields = $this->serviceFieldsToObject($service->fields);

            // Make sure auto renew is off
            $domains = new NamesiloDomains($api);
            $response = $domains->setAutoRenewal($fields->{'domain'}, false);
            $this->processResponse($api, $response);

            if ($this->Input->errors()) {
                return;
            }
        }

        return;
    }

    /**
     * Allows the module to perform an action when the service is ready to renew.
     * Sets Input errors on failure, preventing the service from renewing.
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param stdClass $parent_package A stdClass object representing the parent service's selected package
     *  (if the current service is an addon service)
     * @param stdClass $parent_service A stdClass object representing the parent service of the service being renewed
     *  (if the current service is an addon service)
     * @return mixed null to maintain the existing meta fields or a numerically indexed array of meta fields to be
     *  stored for this service containing:
     *
     *      - key The key for this meta field
     *      - value The value for this key
     *      - encrypted Whether or not this field should be encrypted (default 0, not encrypted)
     * @see Module::getModule()
     * @see Module::getModuleRow()
     */
    public function renewService($package, $service, $parent_package = null, $parent_service = null, $years = null)
    {
        $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');

        // Renew domain renewDomain?version=1&type=xml&key=12345&domain=namesilo.com&years=2
        if ($package->meta->type == 'domain') {
            $fields = $this->serviceFieldsToObject($service->fields);

            $vars = [
                'domain' => $fields->{'domain'},
                'years' => 1
            ];

            if (!empty($row->meta->payment_id)) {
                $vars['payment_id'] = $row->meta->payment_id;
            }

            if (!$years) {
                foreach ($package->pricing as $pricing) {
                    if ($pricing->id == $service->pricing_id) {
                        $vars['years'] = $pricing->term;
                        break;
                    }
                }
            } else {
                $vars['years'] = $years;
            }

            $domains = new NamesiloDomains($api);
            $response = $domains->renew($vars);
            $this->processResponse($api, $response);

            if ($this->Input->errors()) {
                return;
            }
        }

        return null;
    }

    /**
     * Validates input data when attempting to add a package, returns the meta
     * data to save when adding a package. Performs any action required to add
     * the package on the remote server. Sets Input errors on failure,
     * preventing the package from being added.
     *
     * @param array An array of key/value pairs used to add the package
     * @return array A numerically indexed array of meta fields to be stored for this package containing:
     *
     *  - key The key for this meta field
     *  - value The value for this key
     *  - encrypted Whether or not this field should be encrypted (default 0, not encrypted)
     * @see Module::getModule()
     * @see Module::getModuleRow()
     */
    public function addPackage(array $vars = null)
    {
        $meta = [];
        if (isset($vars['meta']) && is_array($vars['meta'])) {
            // Return all package meta fields
            foreach ($vars['meta'] as $key => $value) {
                $meta[] = [
                    'key' => $key,
                    'value' => $value,
                    'encrypted' => 0
                ];
            }
        }

        return $meta;
    }

    /**
     * Validates input data when attempting to edit a package, returns the meta
     * data to save when editing a package. Performs any action required to edit
     * the package on the remote server. Sets Input errors on failure,
     * preventing the package from being edited.
     *
     * @param stdClass $package A stdClass object representing the selected package
     * @param array An array of key/value pairs used to edit the package
     * @return array A numerically indexed array of meta fields to be stored for this package containing:
     *
     *  - key The key for this meta field
     *  - value The value for this key
     *  - encrypted Whether or not this field should be encrypted (default 0, not encrypted)
     * @see Module::getModule()
     * @see Module::getModuleRow()
     */
    public function editPackage($package, array $vars = null)
    {
        $meta = [];
        if (isset($vars['meta']) && is_array($vars['meta'])) {
            // Return all package meta fields
            foreach ($vars['meta'] as $key => $value) {
                $meta[] = [
                    'key' => $key,
                    'value' => $value,
                    'encrypted' => 0
                ];
            }
        }

        return $meta;
    }

    /**
     * Returns the rendered view of the manage module page
     *
     * @param mixed $module A stdClass object representing the module and its rows
     * @param array $vars An array of post data submitted to or on the manage module page
     *  (used to repopulate fields after an error)
     * @return string HTML content containing information to display when viewing the manager module page
     */
    public function manageModule($module, array &$vars)
    {
        // Load the required models
        Loader::loadModels($this, ['Languages', 'Settings', 'Currencies', 'Packages']);

        // Load the view into this object, so helpers can be automatically added to the view
        $this->view = new View('manage', 'default');
        $this->view->base_uri = $this->base_uri;
        $this->view->setDefaultView(self::$defaultModuleView);

        // Load the helpers required for this view
        Loader::loadHelpers($this, ['Form', 'Html', 'Widget']);

        #
        #
        # TODO: add tab to check status of all transfers: check if possible with Namesilo...
        # ref: NamesiloDomainsTransfer->getList()
        #
        #
        $link_buttons = [];
        foreach ($module->rows as $row) {
            if (isset($row->meta->key)) {
                $link_buttons = [
                    [
                        'name' => Language::_('Namesilo.manage.audit_domains', true),
                        'attributes' => [
                            'href' => $this->base_uri . 'settings/company/modules/addrow/' . $module->id .
                                '?action=audit_domains'
                        ]
                    ]
                ];
                break;
            }
        }

        $this->view->set('module', $module);
        $this->view->set('link_buttons', $link_buttons);
        $this->view->set('module', $module);

        return $this->view->fetch();
    }

    /**
     * Returns the rendered view of the add module row page
     *
     * @param array $vars An array of post data submitted to or on the add module row page
     *  (used to repopulate fields after an error)
     * @return string HTML content containing information to display when viewing the add module row page
     */
    public function manageAddRow(array &$vars)
    {
        $action = $_GET['action'] ?? null;

        // Load the view into this object, so helpers can be automatically added to the view
        $this->view = new View((!empty($action) ? $action : 'add_row'), 'default');
        $this->view->base_uri = $this->base_uri;
        $this->view->setDefaultView(self::$defaultModuleView);

        // Load the helpers and models required for this view
        Loader::loadHelpers($this, ['Form', 'Html', 'Widget']);
        Loader::loadModels($this, ['Services', 'ModuleManager', 'Clients', 'ClientGroups']);

        if ($action == 'audit_domains') {
            $vars = [];
            $module_row = $this->getRow();

            $api = $this->getApi(
                $module_row->meta->user,
                $module_row->meta->key,
                $module_row->meta->sandbox == 'true',
                null,
                true
            );
            $domains = new NamesiloDomains($api);

            if ($module_row->meta->portfolio) {
                $vars['portfolio'] = $module_row->meta->portfolio;
            }

            $response = $domains->getList($vars)->response();
            $domain_list = ($response->domains->domain ?? null);

            $vars['domains'] = [];

            if (!empty($domain_list)) {
                if (!is_array($domain_list)) {
                    $domain_list = [$domain_list];
                }

                foreach ($domain_list as $domain) {
                    $record = $this->Record->select()->from('services')->leftJoin(
                        'service_fields',
                        'services.id',
                        '=',
                        'service_fields.service_id',
                        false
                    )->where('services.status', 'IN', ['active', 'suspended'])->where(
                        'service_fields.value',
                        '=',
                        $domain
                    )->where('services.module_row_id', '=', $module_row->id)->where(
                        'service_fields.key',
                        '=',
                        'domain'
                    )->numResults();

                    if (!$record) {
                        $vars['domains'][] = $domain;
                    }
                }
            }

            // Fetch module
            Loader::loadModels($this, ['ModuleManager']);
            $module = $this->ModuleManager->getByClass(
                \Illuminate\Support\Str::snake(get_class($this)),
                Configure::get('Blesta.company_id')
            );
            $module = ($module[0] ?? []);
            $this->view->set('module', (object) $module);

            // Set view
            $this->view->set('vars', (object) $vars);

            return $this->view->fetch();
        } elseif ($action == 'get_renew_info') {
            $service_id = $_GET['service_id'] ?? null;
            if (is_null($service_id)) {
                // exit() to prevent any output other than json from being rendered
                exit();
            }

            // Load the API
            $module_row = $this->getRow();
            $api = $this->getApi(
                $module_row->meta->user,
                $module_row->meta->key,
                $module_row->meta->sandbox == 'true',
                null,
                true
            );

            // Get the domain renewal details for the service
            $domains = new NamesiloDomains($api);
            $vars = $this->getRenewInfo($service_id, $domains);

            exit(json_encode($vars));
        } else {
            // Set unspecified checkboxes
            if (empty($vars['sandbox'])) {
                $vars['sandbox'] = 'false';
            }

            // Fetch module
            Loader::loadModels($this, ['ModuleManager']);
            $module = $this->ModuleManager->getByClass(
                \Illuminate\Support\Str::snake(get_class($this)),
                Configure::get('Blesta.company_id')
            );
            $module = ($module[0] ?? []);
            $this->view->set('module', (object) $module);

            // Set view
            $this->view->set('vars', (object) $vars);

            return $this->view->fetch();
        }
    }

    /**
     * Returns the rendered view of the edit module row page
     *
     * @param stdClass $module_row The stdClass representation of the existing module row
     * @param array $vars An array of post data submitted to or on the edit module row page
     *  (used to repopulate fields after an error)
     * @return string HTML content containing information to display when viewing the edit module row page
     */
    public function manageEditRow($module_row, array &$vars)
    {
        // Load the view into this object, so helpers can be automatically added to the view
        $this->view = new View('edit_row', 'default');
        $this->view->base_uri = $this->base_uri;
        $this->view->setDefaultView(self::$defaultModuleView);

        // Load the helpers required for this view
        Loader::loadHelpers($this, ['Form', 'Html', 'Widget']);

        if (empty($vars)) {
            $vars = (array) $module_row->meta;
        }

        // Fetch module
        Loader::loadModels($this, ['ModuleManager']);
        $module = $this->ModuleManager->getByClass(
            \Illuminate\Support\Str::snake(get_class($this)),
            Configure::get('Blesta.company_id')
        );
        $module = ($module[0] ?? []);
        $this->view->set('module', (object) $module);
        $this->view->set('vars', (object) $vars);

        return $this->view->fetch();
    }

    /**
     * Adds the module row on the remote server. Sets Input errors on failure,
     * preventing the row from being added.
     *
     * @param array $vars An array of module info to add
     * @return array A numerically indexed array of meta fields for the module row containing:
     *
     *  - key The key for this meta field
     *  - value The value for this key
     *  - encrypted Whether or not this field should be encrypted (default 0, not encrypted)
     */
    public function addModuleRow(array &$vars)
    {
        $meta_fields = [
            'user',
            'key',
            'sandbox',
            'portfolio',
            'payment_id',
            'namesilo_module',
            'client_contacts',
            'auto_renew_new',
            'use_account_contact'
        ];
        $encrypted_fields = ['key'];

        // Set unspecified checkboxes
        if (empty($vars['sandbox'])) {
            $vars['sandbox'] = 'false';
        }
        // client_contacts defaults to on, so only an unchecked box on the add row form turns it off,
        // not a request (e.g. through the API) that leaves the field out
        if (empty($vars['client_contacts'])) {
            $vars['client_contacts'] = isset($vars['namesilo_module']) ? 'false' : 'true';
        }
        if (empty($vars['auto_renew_new'])) {
            $vars['auto_renew_new'] = 'false';
        }
        if (empty($vars['use_account_contact'])) {
            $vars['use_account_contact'] = 'false';
        }

        $this->Input->setRules($this->getRowRules($vars));

        // Validate module row
        if ($this->Input->validates($vars)) {
            // Build the meta data for this row
            $meta = [];
            foreach ($vars as $key => $value) {
                if (in_array($key, $meta_fields)) {
                    $meta[] = [
                        'key' => $key,
                        'value' => $value,
                        'encrypted' => in_array($key, $encrypted_fields) ? 1 : 0
                    ];
                }
            }

            return $meta;
        }
    }

    /**
     * Edits the module row on the remote server. Sets Input errors on failure,
     * preventing the row from being updated.
     *
     * @param stdClass $module_row The stdClass representation of the existing module row
     * @param array $vars An array of module info to update
     * @return array A numerically indexed array of meta fields for the module row containing:
     *
     *  - key The key for this meta field
     *  - value The value for this key
     *  - encrypted Whether or not this field should be encrypted (default 0, not encrypted)
     */
    public function editModuleRow($module_row, array &$vars)
    {
        $meta_fields = [
            'user',
            'key',
            'sandbox',
            'portfolio',
            'payment_id',
            'namesilo_module',
            'client_contacts',
            'auto_renew_new',
            'use_account_contact'
        ];
        $encrypted_fields = ['key'];

        // Set unspecified checkboxes
        if (empty($vars['sandbox'])) {
            $vars['sandbox'] = 'false';
        }
        // client_contacts defaults to on, so only an unchecked box on the edit row form turns it off;
        // a request (e.g. through the API) that leaves the field out keeps the saved value
        if (empty($vars['client_contacts'])) {
            if (isset($vars['namesilo_module'])) {
                $vars['client_contacts'] = 'false';
            } else {
                unset($vars['client_contacts']);
            }
        }
        if (empty($vars['auto_renew_new'])) {
            $vars['auto_renew_new'] = 'false';
        }
        if (empty($vars['use_account_contact'])) {
            $vars['use_account_contact'] = 'false';
        }

        // Merge package settings on to the module row meta
        $module_row_meta = array_merge((array) $module_row->meta, $vars);

        $this->Input->setRules($this->getRowRules($vars));

        // Validate module row
        if ($this->Input->validates($vars)) {
            // Build the meta data for this row
            $meta = [];
            foreach ($module_row_meta as $key => $value) {
                if (in_array($key, $meta_fields) || array_key_exists($key, (array) $module_row->meta)) {
                    $meta[] = [
                        'key' => $key,
                        'value' => $value,
                        'encrypted' => in_array($key, $encrypted_fields) ? 1 : 0
                    ];
                }
            }

            return $meta;
        }
    }

    /**
     * Returns all fields used when adding/editing a package, including any
     * javascript to execute when the page is rendered with these fields.
     *
     * @param $vars stdClass A stdClass object representing a set of post fields
     * @return ModuleFields A ModuleFields object, containg the fields to render as well as any additional
     *  HTML markup to include
     */
    public function getPackageFields($vars = null)
    {
        Loader::loadHelpers($this, ['Html']);

        // Fetch all packages available for the given server or server group
        $module_row = null;
        if (isset($vars->module_group) && $vars->module_group == '') {
            if (isset($vars->module_row) && $vars->module_row > 0) {
                $module_row = $this->getModuleRow($vars->module_row);
            } else {
                $rows = $this->getModuleRows();
                if (isset($rows[0])) {
                    $module_row = $rows[0];
                }
                unset($rows);
            }
        } else {
            // Fetch the 1st server from the list of servers in the selected group
            $rows = $this->getModuleRows($vars->module_group ?? null);
            if (isset($rows[0])) {
                $module_row = $rows[0];
            }
            unset($rows);
        }

        $fields = new ModuleFields();

        $types = [
            'domain' => Language::_('Namesilo.package_fields.type_domain', true),
        ];

        // Set type of package
        $type = $fields->label(
            Language::_('Namesilo.package_fields.type', true),
            'namesilo_type'
        );
        $type->attach(
            $fields->fieldSelect(
                'meta[type]',
                $types,
                ($vars->meta['type'] ?? null),
                ['id' => 'namesilo_type']
            )
        );
        $fields->setField($type);

        // Set all TLD checkboxes
        $tld_options = $fields->label(Language::_('Namesilo.package_fields.tld_options', true));

        $tlds = $this->getTlds();
        sort($tlds);

        foreach ($tlds as $tld) {
            $tld_label = $fields->label($tld, 'tld_' . $tld);
            $tld_options->attach(
                $fields->fieldCheckbox(
                    'meta[tlds][]',
                    $tld,
                    (isset($vars->meta['tlds']) && in_array($tld, $vars->meta['tlds'])),
                    ['id' => 'tld_' . $tld],
                    $tld_label
                )
            );
        }
        $fields->setField($tld_options);

        $epp_code_label = $fields->label(Language::_('Namesilo.package_fields.epp_code', true));
        $epp_code_label->attach(
            $fields->fieldCheckbox(
                'meta[epp_code]',
                '1',
                $vars->meta['epp_code'] ?? '0' == '1',
                ['id' => 'epp_code'],
                $fields->label(Language::_('Namesilo.package_fields.enable_epp_code', true), 'epp_code')
            )
        );
        $fields->setField($epp_code_label);

        // Set nameservers
        for ($i = 1; $i <= 5; $i++) {
            $type = $fields->label(Language::_('Namesilo.package_fields.ns' . $i, true), 'namesilo_ns' . $i);
            $type->attach(
                $fields->fieldText(
                    'meta[ns][]',
                    ($vars->meta['ns'][$i - 1] ?? null),
                    ['id' => 'namesilo_ns' . $i]
                )
            );
            $fields->setField($type);
        }

        $fields->setHtml(
            "
            <script type=\"text/javascript\">
                $(document).ready(function() {
                    toggleTldOptions($('#namesilo_type').val());

                    // Re-fetch module options
                    $('#namesilo_type').change(function() {
                        toggleTldOptions($(this).val());
                    });

                    function toggleTldOptions(type) {
                        if (type == 'ssl')
                            $('.namesilo_tlds').hide();
                        else
                            $('.namesilo_tlds').show();
                    }
                });
            </script>
        "
        );

        return $fields;
    }

    /**
     * Returns all fields to display to an admin attempting to add a service with the module
     *
     * @param stdClass $package A stdClass object representing the selected package
     * @param $vars stdClass A stdClass object representing a set of post fields
     * @return ModuleFields A ModuleFields object, containg the fields to render as well as any additional
     *  HTML markup to include
     */
    public function getAdminAddFields($package, $vars = null)
    {
        Loader::loadHelpers($this, ['Form', 'Html']);

        if ($package->meta->type == 'domain') {
            // Set default name servers
            if (!isset($vars->ns1) && isset($package->meta->ns)) {
                $i = 1;
                foreach ($package->meta->ns as $ns) {
                    $vars->{'ns' . $i++} = $ns;
                }
            }

            // Handle transfer request
            if ((isset($vars->transfer) && $vars->transfer) || (isset($vars->auth) && $vars->auth)) {
                return $this->arrayToModuleFields(Configure::get('Namesilo.transfer_fields'), null, $vars);
            } else {
                // Handle domain registration
                #
                # TODO: Select TLD, then display additional fields
                #

                $fields = Configure::get('Namesilo.transfer_fields');

                foreach ($package->meta->tlds as $tld) {
                    if ($tld == '.ca') {
                        $fields = array_merge(
                            $fields,
                            (array) Configure::get('Namesilo.domain_fields' . $tld)
                        );

                        // .ca domains can't have traditional whois privacy
                        if ($tld == '.ca') {
                            unset($fields['private']);
                        }
                    }
                }

                $fields['transfer'] = [
                    'label' => Language::_('Namesilo.domain.DomainAction', true),
                    'type' => 'radio',
                    'value' => '1',
                    'options' => [
                        '0' => 'Register',
                        '1' => 'Transfer',
                    ],
                ];

                $fields['auth'] = [
                    'label' => Language::_('Namesilo.transfer.EPPCode', true),
                    'type' => 'text',
                ];

                $module_fields = $this->arrayToModuleFields(
                    array_merge($fields, Configure::get('Namesilo.nameserver_fields')),
                    null,
                    $vars
                );

                $module_fields->setHtml(
                    "
                    <script type=\"text/javascript\">
                        $(document).ready(function() {
                            $('#transfer_id_0').prop('checked', true);
                            $('#auth_id').closest('li').hide();
                            // Set whether to show or hide the ACL option
                            $('#auth').closest('li').hide();
                            if ($('input[name=\"transfer\"]:checked').val() == '1') {
                                $('#auth_id').closest('li').show();
                            }

                            $('input[name=\"transfer\"]').change(function() {
                                if ($('input[name=\"transfer\"]:checked').val() == '1') {
                                    $('#auth_id').closest('li').show();
                                    $('#ns1_id').closest('li').hide();
                                    $('#ns2_id').closest('li').hide();
                                    $('#ns3_id').closest('li').hide();
                                    $('#ns4_id').closest('li').hide();
                                    $('#ns5_id').closest('li').hide();
                                } else {
                                    $('#auth_id').closest('li').hide();
                                    $('#ns1_id').closest('li').show();
                                    $('#ns2_id').closest('li').show();
                                    $('#ns3_id').closest('li').show();
                                    $('#ns4_id').closest('li').show();
                                    $('#ns5_id').closest('li').show();
                                }
                            });

                            $('input[name=\"transfer\"]').change();
                        });
                    </script>"
                );

                // Build the domain fields
                $fields = $this->buildDomainModuleFields($vars);
                if ($fields) {
                    $module_fields = $fields;
                }
            }
        }

        return ($module_fields ?? new ModuleFields());
    }

    /**
     * Returns all fields to display to a client attempting to add a service with the module
     *
     * @param stdClass $package A stdClass object representing the selected package
     * @param $vars stdClass A stdClass object representing a set of post fields
     * @return ModuleFields A ModuleFields object, containg the fields to render as well as any additional
     *  HTML markup to include
     */
    public function getClientAddFields($package, $vars = null)
    {

        // Handle universal domain name
        if (isset($vars->domain)) {
            $vars->domain = $vars->domain;
        }

        if ($package->meta->type == 'domain') {
            // Set default name servers
            if (!isset($vars->ns) && isset($package->meta->ns)) {
                $i = 1;
                foreach ($package->meta->ns as $ns) {
                    $vars->{'ns' . $i++} = $ns;
                }
            }

            if (isset($vars->domain)) {
                $tld = $this->getTld($vars->domain);
            }

            // Handle transfer request
            if ((isset($vars->transfer) && $vars->transfer) || isset($vars->auth)) {
                $fields = array_merge(
                    Configure::get('Namesilo.transfer_fields'),
                    (array) Configure::get('Namesilo.domain_fields' . $tld)
                );

                // .ca domains can't have traditional whois privacy
                if ($tld == '.ca') {
                    unset($fields['private']);
                }

                // We should already have the domain name don't make editable
                $fields['domain']['type'] = 'hidden';
                $fields['domain']['label'] = null;
                // we already know we're doing a transfer, don't make it editable
                $fields['transfer']['type'] = 'hidden';
                $fields['transfer']['label'] = null;

                $module_fields = $this->arrayToModuleFields($fields, null, $vars);

                return $module_fields;
            } else {
                // Handle domain registration
                $fields = array_merge(
                    Configure::get('Namesilo.nameserver_fields'),
                    Configure::get('Namesilo.domain_fields'),
                    (array) Configure::get('Namesilo.domain_fields' . $tld)
                );

                // .ca domains can't have traditional whois privacy
                if ($tld == '.ca') {
                    unset($fields['private']);
                }

                // We should already have the domain name don't make editable
                $fields['domain']['type'] = 'hidden';
                $fields['domain']['label'] = null;

                $module_fields = $this->arrayToModuleFields($fields, null, $vars);
            }
        }

        // Determine whether this is an AJAX request
        return ($module_fields ?? new ModuleFields());
    }

    /**
     * Builds and returns the module fields for domain registration
     *
     * @param stdClass $vars An stdClass object representing the input vars
     * @param $client True if rendering the client view, or false for the admin (optional, default false)
     * return mixed The module fields for this service, or false if none could be created
     */
    private function buildDomainModuleFields($vars, $client = false)
    {
        if (isset($vars->domain)) {
            $tld = $this->getTld($vars->domain);

            $extension_fields = Configure::get('Namesilo.domain_fields' . $tld);
            if ($extension_fields) {
                // Set the fields
                $fields = array_merge(Configure::get('Namesilo.domain_fields'), $extension_fields);

                $fields = !isset($vars->transfer) || $vars->transfer == '0' ? array_merge($fields, Configure::get('Namesilo.nameserver_fields')) : array_merge($fields, Configure::get('Namesilo.transfer_fields'));

                if ($client) {
                    // We should already have the domain name don't make editable
                    $fields['domain']['type'] = 'hidden';
                    $fields['domain']['label'] = null;
                }

                // Build the module fields
                $module_fields = new ModuleFields();

                // Allow AJAX requests
                $ajax = $module_fields->fieldHidden('allow_ajax', 'true', ['id' => 'namesilo_allow_ajax']);
                $module_fields->setField($ajax);
                $please_select = ['' => Language::_('AppController.select.please', true)];

                foreach ($fields as $key => $field) {
                    // Build the field
                    $label = $module_fields->label(($field['label'] ?? ''), $key);

                    $type = null;
                    if ($field['type'] == 'text') {
                        $type = $module_fields->fieldText(
                            $key,
                            ($vars->{$key} ??
                                ($field['options'] ?? '')),
                            ['id' => $key]
                        );
                    } elseif ($field['type'] == 'select') {
                        $type = $module_fields->fieldSelect(
                            $key,
                            (isset($field['options']) ? $please_select + $field['options'] : $please_select),
                            ($vars->{$key} ?? ''),
                            ['id' => $key]
                        );
                    } elseif ($field['type'] == 'checkbox') {
                        $type = $module_fields->fieldCheckbox($key, ($field['options'] ?? 1));
                        $label = $module_fields->label(($field['label'] ?? ''), $key);
                    } elseif ($field['type'] == 'hidden') {
                        $type = $module_fields->fieldHidden(
                            $key,
                            ($vars->{$key} ??
                                ($field['options'] ?? '')),
                            ['id' => $key]
                        );
                    }

                    // Include a tooltip if set
                    if (!empty($field['tooltip'])) {
                        $label->attach($module_fields->tooltip($field['tooltip']));
                    }

                    if ($type) {
                        $label->attach($type);
                        $module_fields->setField($label);
                    }
                }
            }
        }

        return ($module_fields ?? false);
    }

    /**
     * Returns all fields to display to an admin attempting to edit a service with the module
     *
     * @param stdClass $package A stdClass object representing the selected package
     * @param $vars stdClass A stdClass object representing a set of post fields
     * @return ModuleFields A ModuleFields object, containg the fields to render as well as any additional
     *  HTML markup to include
     */
    public function getAdminEditFields($package, $vars = null)
    {
        Loader::loadHelpers($this, ['Html']);

        $fields = new ModuleFields();

        // Create domain label
        $domain = $fields->label(Language::_('Namesilo.manage.manual_renewal', true), 'renew');
        // Create domain field and attach to domain label
        $domain->attach(
            $fields->fieldSelect(
                'renew',
                [0, '1 year', '2 years', '3 years', '4 years', '5 years'],
                ($vars->renew ?? null),
                ['id' => 'renew']
            )
        );
        // Set the label as a field
        $fields->setField($domain);

        return $fields;
    }

    /**
     * Fetches the HTML content to display when viewing the service info in the
     * admin interface.
     *
     * @param stdClass $service A stdClass object representing the service
     * @param stdClass $package A stdClass object representing the service's package
     * @return string HTML content containing information to display when viewing the service info
     */
    public function getAdminServiceInfo($service, $package)
    {
        return '';
    }

    /**
     * Fetches the HTML content to display when viewing the service info in the
     * client interface.
     *
     * @param stdClass $service A stdClass object representing the service
     * @param stdClass $package A stdClass object representing the service's package
     * @return string HTML content containing information to display when viewing the service info
     */
    public function getClientServiceInfo($service, $package)
    {
        return '';
    }

    /**
     * Returns all tabs to display to an admin when managing a service
     *
     * @param stdClass $service A stdClass object representing the service
     * @return array An array of tabs in the format of method => title.
     *  Example: ['methodName' => "Title", 'methodName2' => "Title2"]
     */
    public function getAdminServiceTabs($service)
    {
        Loader::loadModels($this, ['Packages']);

        $package = $this->Packages->get($service->package_id ?? $service->package->id);

        if ($package->meta->type == 'domain') {
            $tabs = [
                'tabWhois' => Language::_('Namesilo.tab_whois.title', true),
                'tabManageContacts' => Language::_('Namesilo.tab_manage_contacts.title', true),
                'tabEmailForwarding' => Language::_('Namesilo.tab_email_forwarding.title', true),
                'tabNameservers' => Language::_('Namesilo.tab_nameservers.title', true),
                'tabHosts' => Language::_('Namesilo.tab_hosts.title', true),
                'tabDomainForwarding' => Language::_('Namesilo.tab_domain_forwarding.title', true),
                'tabDnssec' => Language::_('Namesilo.tab_dnssec.title', true),
                'tabDnsRecords' => Language::_('Namesilo.tab_dnsrecord.title', true),
                'tabSettings' => Language::_('Namesilo.tab_settings.title', true),
                'tabAdminActions' => Language::_('Namesilo.tab_adminactions.title', true),
            ];

            // Check if DNS Management is enabled
            if (!$this->featureServiceEnabled('dns_management', $service)) {
                unset($tabs['tabDnssec'], $tabs['tabDnsRecords']);
            }

            // Check if Email Forwarding is enabled
            if (!$this->featureServiceEnabled('email_forwarding', $service)) {
                unset($tabs['tabEmailForwarding']);
            }

            return $tabs;
        }
    }

    /**
     * Returns all tabs to display to a client when managing a service.
     *
     * @param stdClass $service A stdClass object representing the service
     * @return array An array of tabs in the format of method => title, or method => array where array contains:
     *
     *  - name (required) The name of the link
     *  - icon (optional) use to display a custom icon
     *  - href (optional) use to link to a different URL
     *      Example:
     *      ['methodName' => "Title", 'methodName2' => "Title2"]
     *      ['methodName' => ['name' => "Title", 'icon' => "icon"]]
     */
    public function getClientServiceTabs($service)
    {
        Loader::loadModels($this, ['Packages']);

        $package = $this->Packages->get($service->package_id ?? $service->package->id);

        if ($package->meta->type == 'domain') {
            $tabs = [
                'tabClientWhois' => [
                    'name' => Language::_('Namesilo.tab_whois.title', true),
                    'icon' => 'fas fa-users'
                ],
                'tabClientManageContacts' => [
                    'name' => Language::_('Namesilo.tab_manage_contacts.title', true),
                    'icon' => 'fas fa-users'
                ],
                'tabClientEmailForwarding' => [
                    'name' => Language::_('Namesilo.tab_email_forwarding.title', true),
                    'icon' => 'fas fa-envelope'
                ],
                'tabClientNameservers' => [
                    'name' => Language::_('Namesilo.tab_nameservers.title', true),
                    'icon' => 'fas fa-server'
                ],
                'tabClientHosts' => [
                    'name' => Language::_('Namesilo.tab_hosts.title', true),
                    'icon' => 'fas fa-hdd'
                ],
                'tabClientDomainForwarding' => [
                    'name' => Language::_('Namesilo.tab_domain_forwarding.title', true),
                    'icon' => 'fas fa-share'
                ],
                'tabClientDnssec' => [
                    'name' => Language::_('Namesilo.tab_dnssec.title', true),
                    'icon' => 'fas fa-globe-americas'
                ],
                'tabClientDnsRecords' => [
                    'name' => Language::_('Namesilo.tab_dnsrecord.title', true),
                    'icon' => 'fas fa-sitemap'
                ],
                'tabClientSettings' => [
                    'name' => Language::_('Namesilo.tab_settings.title', true),
                    'icon' => 'fas fa-cog'
                ]
            ];

            // Check if DNS Management is enabled
            if (!$this->featureServiceEnabled('dns_management', $service)) {
                unset($tabs['tabClientDnssec'], $tabs['tabClientDnsRecords']);
            }

            // Check if Email Forwarding is enabled
            if (!$this->featureServiceEnabled('email_forwarding', $service)) {
                unset($tabs['tabClientEmailForwarding']);
            }

            // Contact management is on unless turned off on the module row
            if (!$this->clientContactsEnabled($service)) {
                unset($tabs['tabClientWhois'], $tabs['tabClientManageContacts']);
            }

            return $tabs;
        }
    }

    /**
     * Checks if a feature is enabled for a given service
     *
     * @param string $feature The name of the feature to check if it's enabled (e.g. id_protection)
     * @param stdClass $service An object representing the service
     * @return bool True if the feature is enabled, false otherwise
     */
    private function featureServiceEnabled($feature, $service)
    {
        // Get service option groups
        foreach ($service->options as $option) {
            if ($option->option_name == $feature) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks if clients may manage WHOIS contacts for a service. On unless turned off on the module row
     *
     * @param stdClass $service An object representing the service
     * @return bool True if the client WHOIS and contact tabs are enabled, false otherwise
     */
    private function clientContactsEnabled($service)
    {
        $row = $this->getModuleRow($service->module_row_id ?? null);

        return ($row->meta->client_contacts ?? 'true') == 'true';
    }

    /**
     * Admin Whois tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabWhois($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageWhois('tab_whois', $package, $service, $get, $post, $files);
    }

    /**
     * Client Whois tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabClientWhois($package, $service, array $get = null, array $post = null, array $files = null)
    {
        if (!$this->clientContactsEnabled($service)) {
            return '';
        }

        return $this->manageClientWhois($package, $service, $post);
    }

    /**
     * Admin Manage Contacts tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabManageContacts($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageManageContacts('tab_manage_contacts', $package, $service, $get, $post, $files);
    }

    /**
     * Client Manage Contacts tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabClientManageContacts($package, $service, array $get = null, array $post = null, array $files = null)
    {
        if (!$this->clientContactsEnabled($service)) {
            return '';
        }

        return $this->manageManageContacts('tab_client_manage_contacts', $package, $service, $get, $post, $files);
    }

    /**
     * Admin Nameservers tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabNameservers($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageNameservers('tab_nameservers', $package, $service, $get, $post, $files);
    }

    /**
     * Admin Hosts tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabHosts($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageHosts('tab_hosts', $package, $service, $get, $post, $files);
    }

    /**
     * Admin Domain Forwarding tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabDomainForwarding($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageDomainForwarding('tab_domain_forwarding', $package, $service, $get, $post, $files);
    }

    /**
     * Admin DNSSEC tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabDnssec($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageDnssec('tab_dnssec', $package, $service, $get, $post, $files);
    }

    /**
     * Admin DNS Records tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabDnsRecords($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageDnsRecords('tab_dnsrecords', $package, $service, $get, $post, $files);
    }

    /**
     * Admin Email Forwarding tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabEmailForwarding($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageEmailForwarding('tab_email_forwarding', $package, $service, $get, $post, $files);
    }

    /**
     * Client Email Forwarding tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabClientEmailForwarding($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageEmailForwarding('tab_client_email_forwarding', $package, $service, $get, $post, $files);
    }

    /**
     * Client Nameservers tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabClientNameservers($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageNameservers('tab_client_nameservers', $package, $service, $get, $post, $files);
    }

    /**
     * Client Hosts tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabClientHosts($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageHosts('tab_client_hosts', $package, $service, $get, $post, $files);
    }

    /**
     * Client Domain Forwarding tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabClientDomainForwarding($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageDomainForwarding('tab_client_domain_forwarding', $package, $service, $get, $post, $files);
    }

    /**
     * Client Dnssec tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabClientDnssec($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageDnssec('tab_client_dnssec', $package, $service, $get, $post, $files);
    }

    /**
     * Client DNS Records tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabClientDnsRecords($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageDnsRecords('tab_client_dnsrecords', $package, $service, $get, $post, $files);
    }

    /**
     * Admin Settings tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabSettings($package, $service, array $get = null, array $post = null, array $files = null)
    {
        return $this->manageSettings('tab_settings', $package, $service, $get, $post, $files);
    }

    /**
     * Client Settings tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabClientSettings($package, $service, array $get = null, array $post = null, array $files = null)
    {
        if (!isset($this->Clients)) {
            Loader::loadModels($this, ['Clients']);
        }
        foreach ($this->Clients->getCustomFieldValues($service->{'client_id'}) as $key => $value) {
            if ($value->{'name'} == 'Disable Domain Transfers' && $value->{'value'} == 'Yes') {
                $this->view = new View('whois_disabled', 'default');
                $this->view->setDefaultView(self::$defaultModuleView);

                return $this->view->fetch();
            }
        }

        return $this->manageSettings('tab_client_settings', $package, $service, $get, $post, $files);
    }

    /**
     * Admin Actions tab
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    public function tabAdminActions($package, $service, array $get = null, array $post = null, array $files = null)
    {
        $vars = new stdClass();

        Loader::load(__DIR__ . DS . 'includes' . DS . 'communication.php');

        $communication = new Communication($service);

        $vars->options = $communication->getNotices();

        if (!empty($post)) {
            $fields = $this->serviceFieldsToObject($service->fields);
            $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
            $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
            $domains = new NamesiloDomains($api);

            if (!empty($post['notice'])) {
                $communication->send($post);
            }

            if (isset($post['action']) && $post['action'] == 'resendAdminEmail') {
                $domain_transfer_info = new NamesiloDomainsTransfer($api);
                $admin_email_vars['domain'] = $fields->domain;
                $transfer_info_response = $domain_transfer_info->resendAdminEmail($admin_email_vars);
                $this->processResponse($api, $transfer_info_response);
            }

            if (!empty($post['eppCode'])) {
                $domains_transfer = new NamesiloDomainsTransfer($api);
                $epp_vars['domain'] = $fields->domain;
                $epp_vars['auth'] = $post['eppCode'];

                $transfer_info = $domains_transfer->updateEpp($epp_vars);
                $this->processResponse($api, $transfer_info);
            }

            if (isset($post['action']) && $post['action'] == 'sync_date') {
                Loader::loadModels($this, ['Services']);

                $domain_info = $domains->getDomainInfo(['domain' => $fields->domain]);
                $this->processResponse($api, $domain_info);

                if (!$this->Input->errors()) {
                    $domain_info = $domain_info->response();
                    $expires = $domain_info->expires;
                    // Store as UTC (Blesta stores date_renews as a UTC wall-clock value; the
                    // system timezone here is UTC). Use 24-hour "H" so a midnight expiry is
                    // not saved as 12:00 (lowercase "h" is 12-hour without an AM/PM marker).
                    $edit_vars['date_renews'] = date('Y-m-d H:i:s', strtotime($expires));
                    $this->Services->edit($service->id, $edit_vars, $bypass_module = true);
                }
            }
        }

        $this->view = new View('tab_admin_actions', 'default');

        Loader::loadHelpers($this, ['Form', 'Html']);

        $this->view->set('vars', $vars);
        $this->view->setDefaultView(self::$defaultModuleView);

        return $this->view->fetch();
    }

    /**
     * Handle assigning contacts to the domain's whois roles (admin Whois tab)
     *
     * @param string $view The view to use
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    private function manageWhois($view, $package, $service, array $get = null, array $post = null, array $files = null)
    {
        // if the domain is pending transfer display a notice of such
        $checkDomainStatus = $this->checkDomainStatus($service, $package);
        if (isset($checkDomainStatus)) {
            return $checkDomainStatus;
        }

        if (!isset($this->ModuleClientMeta)) {
            Loader::loadModels($this, ['ModuleClientMeta']);
        }
        // Load the API command
        $domains = $this->loadApiCommand('Domains', $service->module_row_id ?? $package->module_row);

        // Initialize variables
        $vars = new stdClass();
        $this->view = new View($view, 'default');
        // Load the helpers required for this view
        Loader::loadHelpers($this, ['Form', 'Html']);
        $sections = ['registrant', 'administrative', 'technical', 'billing'];
        $fields = $this->serviceFieldsToObject($service->fields);

        // Get the current contact IDs
        if (!($contact_ids = $this->getContactsByDomain($domains, $fields->domain))) {
            return false;
        }

        $contacts = [];
        $module = $this->getModule();
        $contact_meta = $this->ModuleClientMeta->get($service->client_id, 'contacts', $module->id, $service->module_row_id);
        if ($contact_meta) {
            foreach (json_decode($contact_meta->value, true) ?? [] as $contact_id => $contact_name) {
                $contacts[$contact_id] = $contact_name . '-' . $contact_id;
            }
        }

        // List the domain's current contacts too (e.g. a shared account contact that isn't one of the
        // client's), so the form shows what is actually set and resubmitting it keeps them
        foreach ($contact_ids as $contact_id) {
            if (!array_key_exists($contact_id, $contacts)) {
                $contacts[$contact_id] = $contact_id;
            }
        }

        if (!empty($post)) {
            $args = ['domain' => $fields->domain];
            foreach ($sections as $section) {
                if (isset($post[$section]) && $post[$section] !== '') {
                    $args[$section] = $post[$section];
                }
            }

            $response = $domains->setContacts($args);
            $this->processResponse($this->api, $response);

            $vars = (object) $post;
        } else {
            $vars = (object) $contact_ids;
        }

        $this->view->set('vars', $vars);
        $this->view->set('contact_ids', $contacts);
        $this->view->set('sections', $sections);
        $this->view->setDefaultView(self::$defaultModuleView);

        return $this->view->fetch();
    }

    /**
     * Gets all the contact IDs for the given domain
     *
     * @param NamesiloDomains $domains_command The API command object to use for the request
     * @param string $domain The domain for which to fetch contacts
     * @return boolean
     */
    private function getContactsByDomain($domains_command, $domain)
    {
        $domainInfo = $domains_command->getDomainInfo(['domain' => $domain]);
        if ((self::$codes[$domainInfo->status()][1] ?? 'fail') == 'fail') {
            $this->processResponse($this->api, $domainInfo);

            return false;
        }

        return $domainInfo->response(true)['contact_ids'] ?? false;
    }

    /**
     * Handle the client Whois tab, which shows the domain's contact details as editable fields
     *
     * NameSilo contacts are profiles that can be assigned to any number of domains, so an edit must not
     * change a contact that other domains or clients may share; see saveClientWhois()
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $post Any POST parameters
     * @return string The string representing the contents of this tab
     */
    private function manageClientWhois($package, $service, array $post = null)
    {
        // if the domain is pending transfer display a notice of such
        $checkDomainStatus = $this->checkDomainStatus($service, $package);
        if (isset($checkDomainStatus)) {
            return $checkDomainStatus;
        }

        // Load the API command
        $domains = $this->loadApiCommand('Domains', $service->module_row_id ?? $package->module_row);

        $this->view = new View('tab_client_whois', 'default');
        // Load the helpers required for this view
        Loader::loadHelpers($this, ['Form', 'Html']);
        $sections = ['registrant', 'administrative', 'technical', 'billing'];
        $whois_fields = Configure::get('Namesilo.whois_fields');
        $fields = $this->serviceFieldsToObject($service->fields);

        // Get the current contact IDs, and each of those contacts once
        if (!($contact_ids = $this->getContactsByDomain($domains, $fields->domain))
            || ($contacts = $this->getContactProfiles($domains, $contact_ids)) === false
        ) {
            return false;
        }

        $details = [];
        $same = [];
        if (!empty($post)) {
            foreach ($sections as $section) {
                $same[$section] = $section != 'registrant' && !empty($post['same_as_registrant'][$section]);
                $details[$section] = $this->contactDetailsFromPost($post[$section] ?? [], $whois_fields);
            }

            if ($this->validateContactDetails($details, $same, $whois_fields)
                && $this->saveClientWhois($domains, $service, $fields->domain, $contact_ids, $contacts, $details, $same)
            ) {
                $this->setMessage('success', Language::_('Namesilo.!success.whois_updated', true));
            }
        } else {
            $registrant_id = (string) ($contact_ids['registrant'] ?? '');
            foreach ($sections as $section) {
                $contact_id = (string) ($contact_ids[$section] ?? '');
                $same[$section] = $section != 'registrant' && $contact_id === $registrant_id;
                $details[$section] = $this->contactDetails($contacts[$contact_id] ?? null, $whois_fields);
            }
        }

        // Build each section's fields, named e.g. registrant[fn]
        $section_fields = [];
        foreach ($sections as $section) {
            $input_fields = [];
            $vars = new stdClass();
            foreach ($whois_fields as $field) {
                $name = $section . '[' . $field['rp'] . ']';
                $input_fields[$name] = [
                    'label' => $field['label'],
                    'type' => $field['type'],
                    'attributes' => ['id' => 'whois_' . $section . '_' . $field['rp']]
                ];
                $vars->{$name} = $details[$section][$field['rp']];
            }

            $section_fields[$section] = $this->arrayToModuleFields($input_fields, null, $vars)->getFields();
        }

        $this->view->set('sections', $sections);
        $this->view->set('section_fields', $section_fields);
        $this->view->set('same', $same);
        $this->view->setDefaultView(self::$defaultModuleView);

        return $this->view->fetch();
    }

    /**
     * Saves the client's edits to the domain's contact details. For each role, the current contact is kept
     * if its details are unchanged, updated in place if it's one of the client's own contacts (and not the
     * NameSilo account's default profile), and otherwise replaced by a new contact holding the submitted
     * details, so a contact shared with other domains or clients is never changed. Sets Input errors and
     * stops at the first failed request.
     *
     * @param NamesiloDomains $domains The API command object to use for the requests
     * @param stdClass $service A stdClass object representing the current service
     * @param string $domain The domain being updated
     * @param array $contact_ids The domain's current contact IDs, keyed by role
     * @param array $contacts The domain's current contacts from contactList, keyed by contact ID (null if unknown)
     * @param array $details The validated submitted details for each role, from contactDetailsFromPost()
     * @param array $same Whether each role is to use the registrant's contact, keyed by role
     * @return bool True if the contact details were saved, false otherwise
     */
    private function saveClientWhois(
        NamesiloDomains $domains,
        $service,
        $domain,
        array $contact_ids,
        array $contacts,
        array $details,
        array $same
    ) {
        if (!isset($this->ModuleClientMeta)) {
            Loader::loadModels($this, ['ModuleClientMeta']);
        }
        $module = $this->getModule();
        $client_contacts = $this->getClientContacts($service, $module->id);
        $whois_fields = Configure::get('Namesilo.whois_fields');
        $registrant = $contacts[(string) ($contact_ids['registrant'] ?? '')] ?? null;

        $results = [];
        // The details each contact will have after this save, keyed by contact ID, for the contacts kept or
        // updated; a contact a role keeps must not then be changed for another role
        $resulting_details = [];
        $updated = [];
        // A contact already holding the given details (serialized), so roles with identical details share one
        $contact_by_details = [];
        foreach ($details as $section => $section_details) {
            if (!empty($same[$section])) {
                $results[$section] = $results['registrant'];
                continue;
            }

            $contact_id = (string) ($contact_ids[$section] ?? '');
            $contact = $contacts[$contact_id] ?? null;
            $current_details = $resulting_details[$contact_id] ?? $this->contactDetails($contact, $whois_fields);
            $details_key = serialize($section_details);

            if ($contact && $section_details === $current_details) {
                // Unchanged, keep this contact
                $results[$section] = $contact_id;
                $resulting_details[$contact_id] = $current_details;
                $contact_by_details[$details_key] = $contact_id;
                continue;
            }

            if (isset($contact_by_details[$details_key])) {
                $results[$section] = $contact_by_details[$details_key];
                continue;
            }

            if ($contact
                && array_key_exists($contact_id, $client_contacts)
                && !$this->isDefaultProfile($contact)
                && !$this->isContactSharedWithOtherClient($contact_id, $service, $module->id)
                && !isset($resulting_details[$contact_id])
            ) {
                // The client's own contact: update it in place, as editing it in Manage Contacts does. Its
                // registry fields (e.g. .us nexus, CIRA) are passed back so they are kept.
                $response = $domains->updateContacts(
                    array_merge(
                        $this->contactRegistryFields($contact),
                        $section_details,
                        ['contact_id' => $contact_id]
                    )
                );
                $this->processResponse($this->api, $response);
                if ($this->Input->errors()) {
                    return false;
                }

                $updated[$contact_id] = true;
                $client_contacts[$contact_id] = $section_details['fn'] . ' ' . $section_details['ln'];
                $this->setClientContacts($service, $module->id, $client_contacts);
            } else {
                // A shared, account or unknown contact: create a new contact for this domain instead,
                // carrying over the registry fields (e.g. .us nexus, CIRA) of the contact it replaces
                $response = $domains->addContacts(
                    array_merge(
                        $this->contactRegistryFields($registrant),
                        $this->contactRegistryFields($contact),
                        $section_details
                    )
                );
                $this->processResponse($this->api, $response);
                $contact_id = (string) ($response->response()->contact_id ?? '');
                if ($this->Input->errors()) {
                    return false;
                } elseif ($contact_id === '') {
                    $this->Input->setErrors($this->getCommonError('invalid'));

                    return false;
                }

                // Add it to the client's contacts now, so it is listed even if a later request fails
                $updated[$contact_id] = true;
                $client_contacts[$contact_id] = $section_details['fn'] . ' ' . $section_details['ln'];
                $this->setClientContacts($service, $module->id, $client_contacts);
            }

            $results[$section] = $contact_id;
            $resulting_details[$contact_id] = $section_details;
            $contact_by_details[$details_key] = $contact_id;
        }

        // Assign the resulting contacts to the domain if any role changed
        $changed = false;
        foreach ($results as $section => $contact_id) {
            $changed = $changed || $contact_id !== (string) ($contact_ids[$section] ?? '');
        }

        if ($changed) {
            $response = $domains->setContacts(array_merge(['domain' => $domain], $results));
            $this->processResponse($this->api, $response);
            if ($this->Input->errors()) {
                return false;
            }
        }

        // Register the client's future domains with the registrant details they entered here, unless they
        // have already chosen a default contact
        if (isset($updated[$results['registrant']])) {
            $default_meta = $this->ModuleClientMeta->get(
                $service->client_id,
                'default_contact_id',
                $module->id,
                $service->module_row_id
            );

            if (!isset($default_meta->value) || $default_meta->value === '') {
                $this->ModuleClientMeta->set(
                    $service->client_id,
                    $module->id,
                    $service->module_row_id,
                    [['key' => 'default_contact_id', 'value' => $results['registrant']]]
                );
            }
        }

        return true;
    }

    /**
     * Fetches the given contacts from NameSilo, each distinct contact ID once
     *
     * @param NamesiloDomains $domains The API command object to use for the requests
     * @param array $contact_ids A list of contact IDs
     * @return array|false The contacts from contactList keyed by contact ID, null for a contact NameSilo
     *  did not return, or false on error
     */
    private function getContactProfiles(NamesiloDomains $domains, array $contact_ids)
    {
        $contacts = [];
        foreach ($contact_ids as $contact_id) {
            $contact_id = (string) $contact_id;
            if ($contact_id === '' || array_key_exists($contact_id, $contacts)) {
                continue;
            }

            $response = $domains->getContacts(['contact_id' => $contact_id]);
            $this->processResponse($this->api, $response);
            if ($this->Input->errors()) {
                return false;
            }

            // A single contact is returned as an object, several as a list
            $contacts[$contact_id] = null;
            $listed = $response->response()->contact ?? [];
            foreach (is_array($listed) ? $listed : [$listed] as $contact) {
                if (is_object($contact) && is_scalar($contact->contact_id ?? null)
                    && (string) $contact->contact_id === $contact_id
                ) {
                    $contacts[$contact_id] = $contact;
                    break;
                }
            }
        }

        return $contacts;
    }

    /**
     * Checks whether a contact is the NameSilo account's default contact profile
     *
     * @param stdClass $contact The contact from contactList
     * @return bool True if the contact is the account's default profile, false otherwise
     */
    private function isDefaultProfile($contact)
    {
        $default_profile = $contact->default_profile ?? null;

        return is_scalar($default_profile) && (string) $default_profile === '1';
    }

    /**
     * A contact listed for another client is shared and cannot be changed in place.
     * Contact IDs are scoped to the registrar account (module row).
     */
    private function isContactSharedWithOtherClient($contact_id, $service, $module_id)
    {
        $rows = $this->Record->select(['value'])->from('module_client_meta')->
            where('module_id', '=', $module_id)->
            where('module_row_id', '=', $service->module_row_id)->
            where('client_id', '!=', $service->client_id)->
            where('key', '=', 'contacts')->fetchAll();
        foreach ($rows as $row) {
            $contacts = json_decode($row->value, true);
            if (is_array($contacts) && array_key_exists($contact_id, $contacts)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Gets a contact's whois details as request fields (e.g. fn, ln), with an empty string for any not set
     *
     * @param stdClass $contact The contact from contactList, or null if unknown
     * @param array $whois_fields The Namesilo.whois_fields config
     * @return array The contact's details, keyed by request field
     */
    private function contactDetails($contact, array $whois_fields)
    {
        $vars = $contact ? (array) $this->formatContact($contact, $whois_fields) : [];

        $details = [];
        foreach ($whois_fields as $field) {
            $details[$field['rp']] = trim($vars[$field['rp']] ?? '');
        }

        return $details;
    }

    /**
     * Gets the submitted whois details for one role as request fields (e.g. fn, ln)
     *
     * @param mixed $input The POST data for the role
     * @param array $whois_fields The Namesilo.whois_fields config
     * @return array The submitted details, keyed by request field
     */
    private function contactDetailsFromPost($input, array $whois_fields)
    {
        $input = is_array($input) ? $input : [];

        $details = [];
        foreach ($whois_fields as $field) {
            $value = $input[$field['rp']] ?? '';
            $details[$field['rp']] = is_scalar($value) ? trim((string) $value) : '';
        }

        return $details;
    }

    /**
     * Gets a contact's registry-specific fields (.us nexus, CIRA, .eu citizenship) and fax as request fields,
     * so they can be kept on a contact created or updated from the whois details alone
     *
     * @param stdClass $contact The contact from contactList, or null if unknown
     * @return array The contact's non-empty registry fields, keyed by request field
     */
    private function contactRegistryFields($contact)
    {
        $registry_fields = [
            'fax' => 'fx',
            'usnc' => 'usnc',
            'usap' => 'usap',
            'calf' => 'calf',
            'caln' => 'caln',
            'caag' => 'caag',
            'cawd' => 'cawd',
            'eucs' => 'eucs'
        ];

        $fields = [];
        foreach ($registry_fields as $contact_field => $request_field) {
            $value = $contact->{$contact_field} ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                $fields[$request_field] = trim((string) $value);
            }
        }

        return $fields;
    }

    /**
     * Validates that the whois details NameSilo requires for a contact were given for each role
     * not using the registrant's contact. Sets Input errors on failure.
     *
     * @param array $details The submitted details for each role, from contactDetailsFromPost()
     * @param array $same Whether each role is to use the registrant's contact, keyed by role
     * @param array $whois_fields The Namesilo.whois_fields config
     * @return bool True if the details are valid, false otherwise
     */
    private function validateContactDetails(array $details, array $same, array $whois_fields)
    {
        $required = ['fn', 'ln', 'ad', 'cy', 'st', 'zp', 'ct', 'em', 'ph'];

        $errors = [];
        foreach ($details as $section => $section_details) {
            if (!empty($same[$section])) {
                continue;
            }

            foreach ($whois_fields as $field) {
                if (in_array($field['rp'], $required) && $section_details[$field['rp']] === '') {
                    $errors[$section . '_' . $field['rp']] = [
                        'empty' => Language::_(
                            'Namesilo.!error.whois_field.empty',
                            true,
                            Language::_('Namesilo.tab_whois.section_' . $section, true),
                            $field['label']
                        )
                    ];
                }
            }
        }

        if ($errors) {
            $this->Input->setErrors($errors);

            return false;
        }

        return true;
    }

    /**
     * Gets the client's own NameSilo contacts from the module client meta
     *
     * @param stdClass $service A stdClass object representing the current service
     * @param int $module_id The ID of this module
     * @return array The client's contact names, keyed by contact ID
     */
    private function getClientContacts($service, $module_id)
    {
        $contact_meta = $this->ModuleClientMeta->get($service->client_id, 'contacts', $module_id, $service->module_row_id);

        return $contact_meta ? (json_decode($contact_meta->value, true) ?? []) : [];
    }

    /**
     * Stores the client's own NameSilo contacts in the module client meta
     *
     * @param stdClass $service A stdClass object representing the current service
     * @param int $module_id The ID of this module
     * @param array $contacts The client's contact names, keyed by contact ID
     */
    private function setClientContacts($service, $module_id, array $contacts)
    {
        $this->ModuleClientMeta->set(
            $service->client_id,
            $module_id,
            $service->module_row_id,
            [['key' => 'contacts', 'value' => json_encode($contacts)]]
        );
    }

    /**
     * Handle managing contact information
     *
     * @param string $view The view to use
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    private function manageManageContacts($view, $package, $service, array $get = null, array $post = null, array $files = null)
    {
        // if the domain is pending transfer display a notice of such
        $checkDomainStatus = $this->checkDomainStatus($service, $package);
        if (isset($checkDomainStatus)) {
            return $checkDomainStatus;
        }

        if (($get['action'] ?? '') == 'manage') {
            return array_key_exists('contact_id', $get) ? $this->handleContactEdit($view, $package, $service, $get, $post) : $this->handleContactAdd($view, $package, $service, $get, $post);
        }

        if (($get['action'] ?? '') == 'delete') {
            $this->handleContactDelete($package, $service, $get, $post);
        }
        return $this->handleContactList($view, $package, $service, $get, $post);
    }

    /**
     * Handle updating contact information
     *
     * @param string $view The view to use
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @return string The string representing the contents of this tab
     */
    private function handleContactEdit($view, $package, $service, array $get = null, array $post)
    {
        if (!isset($this->ModuleClientMeta)) {
            Loader::loadModels($this, ['ModuleClientMeta']);
        }
        $contacts = [];
        $module = $this->getModule();
        $contact_meta = $this->ModuleClientMeta->get($service->client_id, 'contacts', $module->id, $service->module_row_id);
        if ($contact_meta) {
            $contacts = json_decode($contact_meta->value, true);
        }

        // Make sure a user only edits their own contact
        if (!array_key_exists($post['contact_id'] ?? $get['contact_id'], $contacts)) {
            return $this->handleContactList($view, $package, $service, $get, $post);
        }

        // Load the API command
        $domains = $this->loadApiCommand('Domains', $service->module_row_id ?? $package->module_row);

        // Initialize variables
        $vars = new stdClass();
        $whois_fields = Configure::get('Namesilo.whois_fields');
        $contact_id = $post['contact_id'] ?? $get['contact_id'];
        $this->view = new View($view == 'tab_manage_contacts' ? 'tab_edit_contact' : 'tab_client_edit_contact', 'default');
        $this->view->base_uri = $this->base_uri;
        // Load the helpers required for this view
        Loader::loadHelpers($this, ['Form', 'Html']);

        // Fetch the current contact from Namesilo
        $response = $domains->getContacts(['contact_id' => $contact_id]);
        if ((self::$codes[$response->status()][1] ?? 'fail') == 'fail') {
            $result = $response->response();
            $message = $result->detail
                ?? (self::$codes[$response->status()][0] ?? null)
                ?? Language::_('Namesilo.!error.contact_lookup_failed', true);

            $this->Input->setErrors(['errors' => ['contact' => $message]]);
            return false;
        }
        $contact = $response->response()->contact ?? null;

        // The account's default contact profile is shared by every domain using it, never let a client change it
        if ($this->isDefaultProfile($response->response()->contact ?? null)
            || $this->isContactSharedWithOtherClient($contact_id, $service, $module->id)
        ) {
            $this->Input->setErrors(
                ['contact_id' => ['invalid' => Language::_('Namesilo.!error.contact_not_allowed', true)]]
            );

            return $this->handleContactList($view, $package, $service, $get, []);
        }

        if (!empty($post)) {
            $update_response = $domains->updateContacts($this->formatContactFields($post));
            $this->processResponse($this->api, $update_response);
            if ((self::$codes[$update_response->status()][1] ?? 'fail') != 'fail') {
                $contacts[$contact_id] = $post['fn'] . ' ' . $post['ln'];
                $this->ModuleClientMeta->set(
                    $service->client_id,
                    $module->id,
                    $service->module_row_id,
                    [['key' => 'contacts', 'value' => json_encode($contacts)]]
                );
            }

            $vars = (object) $post;
        } else {
            $vars = $this->formatContact($contact, $whois_fields);
        }

        $all_fields = [];
        foreach ($whois_fields as $value) {
            $key = $value['rp'];
            $all_fields[$key] = $value;
        }

        $service_fields = $this->serviceFieldsToObject($service->fields);
        $tld = $this->getTld($service_fields->domain);
        if ($tld == '.ca' || $tld == '.us') {
            $tld_fields = (array) Configure::get('Namesilo.domain_fields' . $tld);

            // Field definitions go to the field list
            $all_fields = array_merge($all_fields, $tld_fields);

            // Values go to $vars, as object properties (posted values win over Namesilo's)
            foreach ($tld_fields as $key => $field) {
                if (!property_exists($vars, $key)) {
                    $vars->{$key} = isset($contact->{$key}) ? (string) $contact->{$key} : null;
                }
            }
        }

        $this->view->set('vars', $vars);
        $this->view->set('contact_id', $contact_id);
        $this->view->set('service', $service);
        $this->view->set('fields', $this->arrayToModuleFields($all_fields, null, $vars)->getFields());
        $this->view->setDefaultView(self::$defaultModuleView);

        return $this->view->fetch();
    }

    /**
     * Handle deleting contact information
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @return string The string representing the contents of this tab
     */
    private function handleContactDelete($package, $service, array $get = null, array $post)
    {
        if (!isset($this->ModuleClientMeta)) {
            Loader::loadModels($this, ['ModuleClientMeta']);
        }
        $contacts = [];
        $module = $this->getModule();
        $contact_meta = $this->ModuleClientMeta->get($service->client_id, 'contacts', $module->id, $service->module_row_id);
        if ($contact_meta) {
            $contacts = json_decode($contact_meta->value, true);
        }

        // Make sure a user only edits their own contact
        if (!array_key_exists($post['contact_id'] ?? $get['contact_id'], $contacts)) {
            $this->Input->setErrors(['errors' => ['contact' => Language::_('Namesilo.!error.contact_not_found', true)]]);
            return;
        }

        // Load the API command
        $domains = $this->loadApiCommand('Domains', $service->module_row_id ?? $package->module_row);
        $contact_id = $post['contact_id'] ?? $get['contact_id'];
        $response = $domains->getContacts(['contact_id' => $contact_id]);
        if ((self::$codes[$response->status()][1] ?? 'fail') == 'fail') {
            return false;
        }

        // The account's default contact profile is shared by every domain using it, never let a client delete it
        if ($this->isDefaultProfile($response->response()->contact ?? null)
            || $this->isContactSharedWithOtherClient($contact_id, $service, $module->id)
        ) {
            $this->Input->setErrors(
                ['contact_id' => ['invalid' => Language::_('Namesilo.!error.contact_not_allowed', true)]]
            );

            return;
        }

        $response = $domains->deleteContacts(['contact_id' => $contact_id]);
        $this->processResponse($this->api, $response);
        if ((self::$codes[$response->status()][1] ?? 'fail') != 'fail') {
            unset($contacts[$contact_id]);
            $this->ModuleClientMeta->set(
                $service->client_id,
                $module->id,
                $service->module_row_id,
                [['key' => 'contacts', 'value' => json_encode($contacts)]]
            );

            $this->setMessage(
                'success',
                Language::_(
                    'Namesilo.!success.contact_deleted',
                    true
                )
            );
        }
    }

    /**
     * Handle updating contact information
     *
     * @param string $view The view to use
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @return string The string representing the contents of this tab
     */
    private function handleContactAdd($view, $package, $service, array $get = null, array $post)
    {
        if (!isset($this->ModuleClientMeta)) {
            Loader::loadModels($this, ['ModuleClientMeta']);
        }
        $contacts = [];
        $module = $this->getModule();
        $contact_meta = $this->ModuleClientMeta->get($service->client_id, 'contacts', $module->id, $service->module_row_id);
        if ($contact_meta) {
            $contacts = json_decode($contact_meta->value, true);
        }

        // Load the API command
        $domains = $this->loadApiCommand('Domains', $service->module_row_id ?? $package->module_row);

        // Initialize variables
        $vars = new stdClass();
        $whois_fields = Configure::get('Namesilo.whois_fields');
        $this->view = new View($view == 'tab_manage_contacts' ? 'tab_edit_contact' : 'tab_client_edit_contact', 'default');
        $this->view->base_uri = $this->base_uri;
        // Load the helpers required for this view
        Loader::loadHelpers($this, ['Form', 'Html']);

        if (!empty($post)) {
            $response = $domains->addContacts($this->formatContactFields($post));
            $this->processResponse($this->api, $response);
            if ((self::$codes[$response->status()][1] ?? 'fail') != 'fail') {
                $contacts[$response->response()->contact_id] = $post['fn'] . ' ' . $post['ln'];
                $this->ModuleClientMeta->set(
                    $service->client_id,
                    $module->id,
                    $service->module_row_id,
                    [['key' => 'contacts', 'value' => json_encode($contacts)]]
                );

                return $this->handleContactList($view, $package, $service, $get);
            }

            $vars = (object) $post;
        }

        $all_fields = [];
        foreach ($whois_fields as $value) {
            $key = $value['rp'];
            $all_fields[$key] = $value;
        }

        $service_fields = $this->serviceFieldsToObject($service->fields);
        $tld = $this->getTld($service_fields->domain);
        if ($tld == '.ca' || $tld == '.us') {
            $tld_fields = (array) Configure::get('Namesilo.domain_fields' . $tld);

            // Field definitions go to the field list
            $all_fields = array_merge($all_fields, $tld_fields);

            // A new contact has no stored values: keep posted values, leave the rest empty
            foreach ($tld_fields as $key => $field) {
                if (!property_exists($vars, $key)) {
                    $vars->{$key} = null;
                }
            }
        }

        $this->view->set('vars', $vars);
        $this->view->set('fields', $this->arrayToModuleFields($all_fields, null, $vars)->getFields());
        $this->view->setDefaultView(self::$defaultModuleView);

        return $this->view->fetch();
    }

    private function formatContact($contact, $whois_fields)
    {
        $vars = ['contact_id' => $contact->contact_id];
        foreach ($contact as $contact_field => $value) {
            if (!array_key_exists($contact_field, $whois_fields) || !is_string($value)) {
                continue;
            }

            $vars[$whois_fields[$contact_field]['rp']] = $value;
        }

        return (object) $vars;
    }

    /**
     * Handle listing contact information
     *
     * @param string $view The view to use
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @return string The string representing the contents of this tab
     */
    private function handleContactList($view, $package, $service, array $get = null, array $post = [])
    {

        if (!isset($this->ModuleClientMeta)) {
            Loader::loadModels($this, ['ModuleClientMeta']);
        }

        if (!isset($this->Session)) {
            Loader::loadModels($this, ['Session']);
        }

        // Load the API command
        $domains = $this->loadApiCommand('Domains', $service->module_row_id ?? $package->module_row);
        $module = $this->getModule();

        // Fetch current client
        $client_id = $service->client_id;
        if ($this->Session->read('blesta_client_id')) {
            $client_id = (int) $this->Session->read('blesta_client_id');
        }

        // Initialize variables
        $vars = new stdClass();
        $this->view = new View($view, 'default');
        $this->view->base_uri = $this->base_uri;

        // Load the helpers required for this view
        Loader::loadHelpers($this, ['Form', 'Html']);

        // The client's own contacts, the only ones that may be set as their default
        $contacts = [];
        $contact_meta = $this->ModuleClientMeta->get($service->client_id, 'contacts', $module->id, $service->module_row_id);
        if ($contact_meta) {
            $contacts = json_decode($contact_meta->value, true) ?? [];
        }

        if (!empty($post)) {
            if (isset($post['submit']) && !empty($post['default_contact_id'])
                && !array_key_exists((string) $post['default_contact_id'], $contacts)
            ) {
                $this->Input->setErrors(
                    ['default_contact_id' => ['invalid' => Language::_('Namesilo.!error.contact_not_allowed', true)]]
                );
            } elseif (isset($post['submit']) && !empty($post['default_contact_id'])) {
                $this->ModuleClientMeta->set(
                    $service->client_id,
                    $module->id,
                    $service->module_row_id,
                    [['key' => 'default_contact_id', 'value' => $post['default_contact_id']]]
                );
            } elseif (isset($post['pull_contacts'])) {
                $module_row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
                $this->synchronizeContactsForModuleRow($module_row, null, $client_id);
            }

            $vars = (object) $post;
        } else {
            $default_meta = $this->ModuleClientMeta->get(
                $service->client_id,
                'default_contact_id',
                $module->id,
                $service->module_row_id
            );

            $vars = (object) ['default_contact_id' => $default_meta->value ?? null];
        }

        $this->view->set('vars', $vars);
        $this->view->set('contacts', $contacts);
        $this->view->set('service', $service);
        $this->view->setDefaultView(self::$defaultModuleView);

        return $this->view->fetch();
    }

    /**
     * Manage domain email forwarders
     *
     * @param string $view The name of the view to fetch
     * @param stdClass $package An stdClass object representing the package
     * @param stdClass $service An stdClass object representing the service
     * @param array $get Any GET arguments (optional)
     * @param array $post Any POST arguments (optional)
     * @param array $files Any FILES data (optional)
     * @return string The rendered view
     */
    private function manageEmailForwarding(
        $view,
        $package,
        $service,
        array $get = null,
        array $post = null,
        array $files = null
    ) {
        $vars = new stdClass();

        // if the domain is pending transfer display a notice of such
        $checkDomainStatus = $this->checkDomainStatus($service, $package);
        if (isset($checkDomainStatus)) {
            return $checkDomainStatus;
        }

        $this->view = new View($view, 'default');

        // Load the helpers required for this view
        Loader::loadHelpers($this, ['Form', 'Html']);

        $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        $email_forwarding = new NamesiloEmailForwarding($api);

        $fields = $this->serviceFieldsToObject($service->fields);

        if (!empty($post)) {
            // Delete email forwarder
            if (!empty($post['delete_email'])) {
                $args = [
                    'domain' => $fields->domain,
                    'email' => explode('@', $post['delete_email'])[0] ?? ''
                ];
                $response = $email_forwarding->deleteEmailForward($args);
                $this->processResponse($api, $response);
            } else {
                $input_errors = [];

                // Each address posts a list of forwarding targets; don't fail on malformed input
                if (!is_array($post['emails'] ?? [])) {
                    $post['emails'] = [];
                }

                // Add a new forwarder
                if (!empty($post['new_email'])) {
                    if (empty($post['new_email_to'])) {
                        $input_errors['new_email_to'] = [
                            'empty' => Language::_('Namesilo.!error.email_forwarding.new_email_to_empty', true)
                        ];
                    } else {
                        $post['emails'][$post['new_email'] . '@' . $fields->domain] = [$post['new_email_to']];
                    }
                }

                // The API accepts at most 5 forwarding targets (forward1-forward5); validate
                // before submitting anything rather than silently sending forward6+
                foreach ($post['emails'] ?? [] as $forwarders) {
                    $non_empty_forwarders = array_filter((array) $forwarders, function ($forwarder) {
                        return $forwarder !== '' && $forwarder !== null;
                    });

                    if (count($non_empty_forwarders) > 5) {
                        $input_errors['emails'] = [
                            'max_forwards' => Language::_('Namesilo.!error.email_forwarding.max_forwards', true)
                        ];
                        break;
                    }
                }

                if (!empty($input_errors)) {
                    $this->Input->setErrors($input_errors);
                } else {
                    // Add or update email forwarders
                    foreach ($post['emails'] ?? [] as $email => $forwarders) {
                        $args_forwarders = [];
                        $i = 1;
                        foreach ((array) $forwarders as $forwarder) {
                            if (!empty($forwarder)) {
                                $args_forwarders['forward' . $i] = $forwarder;
                                $i++;
                            }
                        }

                        // The API wants only the local part of the address (or "*" for a
                        // catch-all); strip a trailing "@<this domain>" if present, otherwise
                        // take everything before the last "@"
                        $domain_suffix = '@' . $fields->domain;
                        if (strcasecmp(substr($email, -strlen($domain_suffix)), $domain_suffix) === 0) {
                            $local_email = substr($email, 0, -strlen($domain_suffix));
                        } else {
                            $at_position = strrpos($email, '@');
                            $local_email = $at_position !== false ? substr($email, 0, $at_position) : $email;
                        }

                        $args = array_merge([
                            'domain' => $fields->domain,
                            'email' => $local_email
                        ], $args_forwarders);
                        $response = $email_forwarding->configureEmailForward($args);
                        $this->processResponse($api, $response);
                    }
                }
            }

            $vars = (object) $post;
        }

        // Get email forwarders
        $response = $email_forwarding->listEmailForwards(['domain' => $fields->domain])->response();
        if (isset($response->addresses)) {
            if (!is_array($response->addresses)) {
                $response->addresses = [$response->addresses];
            }

            $vars->addresses = [];
            foreach ($response->addresses as $address) {
                if (isset($address->forwards_to) && !is_array($address->forwards_to)) {
                    $address->forwards_to = [$address->forwards_to];
                }

                $vars->addresses[] = $address;
            }
        }

        // Show nameservers alert
        $this->validateAndAlertNameservers($fields->domain, $row->id ?? null);

        $this->view->set('vars', $vars);
        $this->view->set('domain', $fields->domain);
        $this->view->setDefaultView(self::$defaultModuleView);

        return $this->view->fetch();
    }

    /**
     * Handle updating nameserver information
     *
     * @param string $view The name of the view to fetch
     * @param stdClass $package An stdClass object representing the package
     * @param stdClass $service An stdClass object representing the service
     * @param array $get Any GET arguments (optional)
     * @param array $post Any POST arguments (optional)
     * @param array $files Any FILES data (optional)
     * @return string The rendered view
     */
    private function manageNameservers(
        $view,
        $package,
        $service,
        array $get = null,
        array $post = null,
        array $files = null
    ) {
        $vars = new stdClass();

        // if the domain is pending transfer display a notice of such
        $checkDomainStatus = $this->checkDomainStatus($service, $package);
        if (isset($checkDomainStatus)) {
            return $checkDomainStatus;
        }

        $this->view = new View($view, 'default');
        // Load the helpers required for this view
        Loader::loadHelpers($this, ['Form', 'Html']);

        $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        $dns = new NamesiloDomainsDns($api);

        $fields = $this->serviceFieldsToObject($service->fields);

        $tld = $this->getTld($fields->domain, $row);
        $sld = substr($fields->domain, 0, -strlen($tld));

        if (!empty($post)) {
            $args = [];
            $i = 1;
            foreach ($post['ns'] as $ns) {
                $args['ns' . $i] = $ns;
                $i++;
            }

            $args['domain'] = $fields->domain;

            $response = $dns->setCustom($args);
            $this->processResponse($api, $response);

            $vars = (object) $post;
        } else {
            $response = $dns->getList(['domain' => $fields->domain])->response();

            if (isset($response->nameservers)) {
                $vars->ns = [];
                foreach ($response->nameservers->nameserver as $ns) {
                    $vars->ns[] = $ns;
                }
            }
        }

        $this->view->set('vars', $vars);
        $this->view->setDefaultView(self::$defaultModuleView);

        return $this->view->fetch();
    }

    /**
     * Since the api only returns XML sometimes the return array/object changes based on the XML
     *
     * @param stdClass $package An stdClass object representing the package
     * @param stdClass $service An stdClass object representing the service
     */
    private function getRegisteredHosts($package, $service)
    {
        $fields = $this->serviceFieldsToObject($service->fields);

        $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        $ns = new NamesiloDomainsNs($api);

        $response = $ns->getInfo(['domain' => $fields->domain])->response();
        $host_obj = new stdClass();
        $hosts = [];

        // lets get our data in a consistent format
        if (isset($response->hosts->host) && isset($response->hosts->ip)) {
            if (!is_array($response->hosts->ip)) {
                $ips[] = $response->hosts->ip;
            } else {
                $ips = $response->hosts->ip;
            }
            $host_obj->host = $response->hosts->host;
            $host_obj->ip = $ips;
            $hosts[0] = $host_obj;

            return $hosts;
        }

        if (isset($response->hosts)) {
            foreach ($response->hosts as $host) {
                if (!is_array($host->ip)) {
                    $ips[] = $host->ip;
                } else {
                    $ips = $host->ip;
                }
                $host_obj->host = $host->host;
                $host_obj->ip = $ips;
                $hosts[] = $host_obj;
                $host_obj = new stdClass();
                $ips = null;
            }
        }

        return $hosts;
    }

    /**
     * Handle updating host information
     *
     * @param string $view The name of the view to fetch
     * @param stdClass $package An stdClass object representing the package
     * @param stdClass $service An stdClass object representing the service
     * @param array $get Any GET arguments (optional)
     * @param array $post Any POST arguments (optional)
     * @param array $files Any FILES data (optional)
     * @return string The rendered view
     */
    private function manageHosts($view, $package, $service, array $get = null, array $post = null, array $files = null)
    {
        $vars = new stdClass();

        // if the domain is pending transfer display a notice of such
        $checkDomainStatus = $this->checkDomainStatus($service, $package);
        if (isset($checkDomainStatus)) {
            return $checkDomainStatus;
        }

        $this->view = new View($view, 'default');
        $this->view->base_uri = $this->base_uri;
        // Load the helpers required for this view
        Loader::loadHelpers($this, ['Form', 'Html']);

        $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        $ns = new NamesiloDomainsNs($api);

        $fields = $this->serviceFieldsToObject($service->fields);
        $this->view->set('domain', $fields->domain);

        if (!empty($post)) {
            foreach ($post['hosts'] ?? [] as $host => $ips) {
                // Renumber the non-empty IPs consecutively from ip1 (the API requires ip1 to
                // be set, and treats the ip# keys positionally, not by form field position).
                // The API allows up to 13 IPs (ip1-ip13); ignore any beyond that.
                $ips_arr = [];
                $ip_index = 1;
                foreach ($ips as $ip) {
                    if ($ip) {
                        if ($ip_index > 13) {
                            break;
                        }

                        $ips_arr['ip' . $ip_index] = $ip;
                        $ip_index++;
                    }
                }

                // if all of the ips are blanked, lets remove the host
                if (!$ips_arr) {
                    $response = $ns->delete(['domain' => $fields->domain, 'current_host' => $host]);
                    $this->processResponse($api, $response);
                } else {
                    $args = array_merge(
                        ['domain' => $fields->domain, 'current_host' => $host, 'new_host' => $host],
                        $ips_arr
                    );
                    $response = $ns->update($args);
                    $this->processResponse($api, $response);
                }
            }

            if (!empty($post['new_host']) && !empty($post['new_host_ip'])) {
                // The API wants the host label only, without the domain name; strip a
                // trailing ".<this domain>" if the user typed the fully-qualified name
                $new_host = $post['new_host'];
                $domain_suffix = '.' . $fields->domain;
                if (strcasecmp(substr($new_host, -strlen($domain_suffix)), $domain_suffix) === 0) {
                    $new_host = substr($new_host, 0, -strlen($domain_suffix));
                }

                $response = $ns->create(
                    ['domain' => $fields->domain, 'new_host' => $new_host, 'ip1' => $post['new_host_ip']]
                );
                $this->processResponse($api, $response);
            }

            $vars = (object) $post;
        }

        $vars->hosts = $this->getRegisteredHosts($package, $service);
        $this->view->set('vars', $vars);
        $this->view->set('client_id', $service->client_id);
        $this->view->set('service_id', $service->id);
        $this->view->setDefaultView(self::$defaultModuleView);

        return $this->view->fetch();
    }

    /**
     * Handle updating host information
     *
     * @param string $view The name of the view to fetch
     * @param stdClass $package An stdClass object representing the package
     * @param stdClass $service An stdClass object representing the service
     * @param array $get Any GET arguments (optional)
     * @param array $post Any POST arguments (optional)
     * @param array $files Any FILES data (optional)
     * @return string The rendered view
     */
    private function manageDnssec($view, $package, $service, array $get = null, array $post = null, array $files = null)
    {
        $vars = new stdClass();

        // if the domain is pending transfer display a notice of such
        $checkDomainStatus = $this->checkDomainStatus($service, $package);
        if (isset($checkDomainStatus)) {
            return $checkDomainStatus;
        }

        $this->view = new View($view, 'default');
        $this->view->base_uri = $this->base_uri;
        // Load the helpers required for this view
        Loader::loadHelpers($this, ['Form', 'Html']);

        $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        $dns = new NamesiloDomainsDns($api);

        $fields = $this->serviceFieldsToObject($service->fields);
        $this->view->set('domain', $fields->domain);

        if (!empty($post)) {
            if (isset($post['action'])) {
                if ($post['action'] == 'addDnssec') {
                    $response = $dns->dnsSecAddRecord(
                        [
                            'domain' => $fields->domain,
                            'digest' => $post['digest'],
                            'keyTag' => $post['keyTag'],
                            'digestType' => $post['digestType'],
                            'alg' => $post['algorithm'],
                        ]
                    );
                    $this->processResponse($api, $response);
                } elseif ($post['action'] == 'deleteDnssec') {
                    $response = $dns->dnsSecDeleteRecord(
                        [
                            'domain' => $fields->domain,
                            'digest' => $post['digest'],
                            'keyTag' => $post['keyTag'],
                            'digestType' => $post['digestType'],
                            'alg' => $post['algorithm'],
                        ]
                    );
                    $this->processResponse($api, $response);
                }
            }
        }

        $ds = $dns->dnsSecListRecords(['domain' => $fields->domain])->response();

        // get a consistent format because xml parsing in php is inconsistent
        if (!isset($ds->ds_record)) {
            $ds->ds_record = [];
        } elseif (!is_array($ds->ds_record)) {
            $ds->ds_record = [$ds->ds_record];
        }

        $vars->selects = Configure::get('Namesilo.dnssec');
        $vars->records = $ds->ds_record;
        $this->view->set('vars', $vars);
        $this->view->set('client_id', $service->client_id);
        $this->view->set('service_id', $service->id);
        $this->view->setDefaultView(self::$defaultModuleView);

        return $this->view->fetch();
    }

    /**
     * Handle updating Domain Forwarding information
     *
     * @param string $view The name of the view to fetch
     * @param stdClass $package An stdClass object representing the package
     * @param stdClass $service An stdClass object representing the service
     * @param array $get Any GET arguments (optional)
     * @param array $post Any POST arguments (optional)
     * @param array $files Any FILES data (optional)
     * @return string The rendered view
     */
    private function manageDomainForwarding(
        $view,
        $package,
        $service,
        array $get = null,
        array $post = null,
        array $files = null
    ) {
        $checkDomainStatus = $this->checkDomainStatus($service, $package);
        if (isset($checkDomainStatus)) {
            return $checkDomainStatus;
        }

        $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        $domains = new NamesiloDomains($api);

        $fields = $this->serviceFieldsToObject($service->fields);

        if (!empty($post)) {
            if (!empty($post['forward_to'])) {
                if (filter_var($post['forward_to'], FILTER_VALIDATE_URL)) {
                    $url_parts = parse_url($post['forward_to']);
                    $address = ($url_parts['host'] ?? '')
                        . (isset($url_parts['port']) ? ':' . $url_parts['port'] : '')
                        . ($url_parts['path'] ?? '')
                        . (isset($url_parts['query']) ? '?' . $url_parts['query'] : '')
                        . (isset($url_parts['fragment']) ? '#' . $url_parts['fragment'] : '');
                    $domain_forward_response = $domains->domainForward([
                        'domain'   => $fields->domain,
                        'protocol' => $url_parts['scheme'] ?? 'https',
                        'address'  => $address,
                        'method'   => $post['forward_method'],
                    ]);
                    $this->processResponse($api, $domain_forward_response);
                } else {
                    $this->Input->setErrors(['forward_to' => ['error' => Language::_('Namesilo.tab_domain_forwarding.invalid_url', true)]]);
                }
            }
        }

        $forward_method = [
            '301'     => Language::_('Namesilo.tab_domain_forwarding.permanent_forward', true),
            '302'     => Language::_('Namesilo.tab_domain_forwarding.temp_forward', true),
            'cloaked' => Language::_('Namesilo.tab_domain_forwarding.cloaked', true),
        ];

        // Map NameSilo's forward_type response values to our method keys, rather than
        // comparing against translated labels which may not match (e.g. "Cloaked Forward"
        // vs our "Cloaked" label)
        $forward_type_methods = [
            'Permanent Forward (301)' => '301',
            'Temporary Forward (302)' => '302',
            'Cloaked Forward'         => 'cloaked',
        ];

        $info_response = $domains->getDomainInfo(['domain' => $fields->domain])->response();

        $this->view = new View($view, 'default');
        $this->view->base_uri = $this->base_uri;
        Loader::loadHelpers($this, ['Form', 'Html']);

        $this->view->set('is_domain_forward', $info_response->traffic_type === 'Forwarded');
        $this->view->set('active_forward_url', $info_response->forward_url);
        $this->view->set('active_forward_method', $forward_type_methods[$info_response->forward_type] ?? null);
        $this->view->set('forward_method', $forward_method);
        $this->view->set('protocol', ['https' => 'https', 'http' => 'http']);
        $this->view->set('info_response', $info_response);
        $this->view->set('domain', $fields->domain);
        $this->view->setDefaultView(self::$defaultModuleView);

        return $this->view->fetch();
    }

    /**
     * Handle updating DNS Record information
     *
     * @param string $view The name of the view to fetch
     * @param stdClass $package An stdClass object representing the package
     * @param stdClass $service An stdClass object representing the service
     * @param array $get Any GET arguments (optional)
     * @param array $post Any POST arguments (optional)
     * @param array $files Any FILES data (optional)
     * @return string The rendered view
     */
    private function manageDnsRecords(
        $view,
        $package,
        $service,
        array $get = null,
        array $post = null,
        array $files = null
    ) {
        $vars = new stdClass();

        // if the domain is pending transfer display a notice of such
        $checkDomainStatus = $this->checkDomainStatus($service, $package);
        if (isset($checkDomainStatus)) {
            return $checkDomainStatus;
        }

        $this->view = new View($view, 'default');
        $this->view->base_uri = $this->base_uri;

        // Load the helpers required for this view
        Loader::loadHelpers($this, ['Form', 'Html']);

        $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        $dns = new NamesiloDomainsDns($api);

        $fields = $this->serviceFieldsToObject($service->fields);
        $this->view->set('domain', $fields->domain);

        // Download the zone as a standard BIND zone file; if the records can't be fetched, show the
        // tab with the error rather than download what would look like an empty zone
        if (($get['export'] ?? null) === 'zone') {
            $records = $this->getDnsRecords($dns, $fields->domain, $api);
            if (!$this->errors()) {
                Loader::loadComponents($this, ['Download']);
                $this->Download->setContentType('text/plain');
                $this->Download->downloadData(
                    $fields->domain . '.txt',
                    $this->buildZoneFile($fields->domain, $records)
                );
                exit;
            }
        }

        if (!empty($post)) {
            if (isset($post['action'])) {
                $success_message = null;

                // Catch input NameSilo would reject before calling it, with a clearer message
                $input_errors = in_array($post['action'], ['addDnsRecord', 'updateDnsRecord'], true)
                    ? $this->validateDnsInput($post)
                    : [];

                // SPF/DMARC/DKIM rules that break the domain's email when violated (one record
                // per host/selector, and DMARC/DKIM only where receivers look for them)
                if (!$input_errors
                    && in_array($post['action'], ['addDnsRecord', 'updateDnsRecord'], true)
                    && ($post['record_type'] ?? '') === 'TXT'
                ) {
                    $dns_fields = $this->getDnsFields($post, $fields);
                    if (self::emailAuthRecordKind($dns_fields['rrvalue']) !== null) {
                        $conflict = $this->emailAuthConflict(
                            $this->getDnsRecords($dns, $fields->domain),
                            $dns_fields['rrhost'],
                            $dns_fields['rrvalue'],
                            !empty($post['record_id']) ? $post['record_id'] : null,
                            $fields->domain
                        );
                        if ($conflict) {
                            $input_errors = [
                                'value' => ['email_auth' => Language::_($conflict['key'], true, ...$conflict['args'])]
                            ];
                        }
                    }
                }

                if ($input_errors) {
                    $this->Input->setErrors($input_errors);
                } elseif ($post['action'] == 'addDnsRecord') {
                    $dns_fields = $this->getDnsFields($post, $fields);
                    $response = $dns->dnsAddRecord($dns_fields);
                    $this->processResponse($api, $response);
                    $success_message = 'Namesilo.!success.dns_record_added';
                } elseif ($post['action'] == 'updateDnsRecord') {
                    $dns_fields = $this->getDnsFields($post, $fields);
                    $response = $dns->dnsUpdateRecord($dns_fields);
                    $this->processResponse($api, $response);
                    $success_message = 'Namesilo.!success.dns_record_updated';
                } elseif ($post['action'] == 'deleteDnsRecord') {
                    $response = $dns->dnsDeleteRecord(
                        [
                            'domain' => $fields->domain,
                            'rrid' => $post['record_id'],
                        ]
                    );
                    $this->processResponse($api, $response);
                    $success_message = 'Namesilo.!success.dns_record_deleted';
                }

                if ($success_message && !$this->errors()) {
                    $this->setMessage('success', Language::_($success_message, true));
                }

                // Keep what was typed when adding fails, so a long value isn't lost
                if ($post['action'] == 'addDnsRecord' && $this->errors()) {
                    $this->view->set('add_record', array_intersect_key(
                        $post,
                        array_flip(['record_type', 'host', 'value', 'distance', 'ttl'])
                    ));
                }
            }
        }

        $records = ['resource_record' => $this->getDnsRecords($dns, $fields->domain)];

        // Show nameservers alert
        $this->validateAndAlertNameservers($fields->domain, $row->id ?? null);

        $vars->selects = Configure::get('Namesilo.dns_records');
        $vars->records = $records['resource_record'];

        $this->view->set('vars', $vars);
        $this->view->set('fields', $fields);
        $this->view->set('client_id', $service->client_id);
        $this->view->set('service_id', $service->id);

        $this->view->setDefaultView(self::$defaultModuleView);

        return $this->view->fetch();
    }

    /**
     * Which email-authentication record a TXT value is, by its required leading version tag:
     * SPF ("v=spf1", RFC 7208 4.5), DMARC ("v=DMARC1", RFC 7489 6.3) or DKIM ("v=DKIM1",
     * RFC 6376 3.6.1). Case-insensitive, since some providers publish "V=SPF1".
     *
     * @param string $value The raw TXT value (already unquoted)
     * @return string|null 'spf', 'dmarc', 'dkim', or null for any other TXT value
     */
    private static function emailAuthRecordKind($value)
    {
        $value = trim((string) $value);
        if (preg_match('/^v=spf1(\s|$)/i', $value)) {
            return 'spf';
        }
        if (preg_match('/^v=dmarc1\s*(;|$)/i', $value)) {
            return 'dmarc';
        }
        if (preg_match('/^v=dkim1\s*(;|$)/i', $value)) {
            return 'dkim';
        }

        return null;
    }

    /**
     * Checks a new or edited TXT value against the email-authentication rules that break mail
     * when violated, and returns the problem as a language key plus arguments (or null):
     *
     *  - a second SPF record at the same host: SPF evaluation returns permerror, so SPF fails
     *    for all of the domain's mail (RFC 7208 3.2 / 4.5)
     *  - a second DMARC record at the same host: receivers ignore DMARC entirely (RFC 7489 6.6.3)
     *  - a second DKIM key at the same selector: results are undefined (RFC 6376 3.6.2.2)
     *  - a DMARC record anywhere but _dmarc (or _dmarc.<subdomain>, or an external report
     *    authorization host <other-domain>._report._dmarc, RFC 7489 7.1), or a DKIM key anywhere
     *    but <selector>._domainkey, where receivers never look for it
     *
     * @param array $records The domain's current records (getDnsRecords())
     * @param string $host The host being saved (relative, as normalizeDnsHost() returns)
     * @param string $value The TXT value being saved (unquoted)
     * @param string|null $record_id The record being edited (excluded from the check), or null
     * @param string $domain The domain
     * @return array|null ['key' => language key, 'args' => [...]] or null when fine
     */
    private function emailAuthConflict(array $records, $host, $value, $record_id, $domain)
    {
        $kind = self::emailAuthRecordKind($value);
        if ($kind === null) {
            return null;
        }

        $fqdn = $host === '' ? $domain : $host . '.' . $domain;
        // Report authorization records ("v=DMARC1" at <other-domain>._report._dmarc) are each
        // one record per host, so the duplicate check below covers them as is
        if ($kind === 'dmarc' && !preg_match('/^(.+\._report\.)?_dmarc(\.|$)/', $host)) {
            return ['key' => 'Namesilo.!error.dns_value.dmarc_host', 'args' => ['_dmarc.' . $domain]];
        }
        if ($kind === 'dkim' && !preg_match('/(^|\.)_domainkey(\.|$)/', $host)) {
            return ['key' => 'Namesilo.!error.dns_value.dkim_host', 'args' => [$domain]];
        }

        foreach ($records as $record) {
            if (!is_array($record) || strtoupper($record['type'] ?? '') !== 'TXT') {
                continue;
            }
            if ($record_id !== null && ($record['record_id'] ?? null) === $record_id) {
                continue;
            }
            if ($this->normalizeDnsHost($record['host'] ?? '', $domain) !== $host) {
                continue;
            }
            // Records created elsewhere may carry literal zone-file quotes; compare unquoted
            $existing = $this->normalizeTxtValue((string) ($record['value'] ?? ''));
            if (self::emailAuthRecordKind($existing) === $kind) {
                return ['key' => 'Namesilo.!error.dns_value.duplicate_' . $kind, 'args' => [$fqdn, $existing]];
            }
        }

        return null;
    }

    /**
     * Checks DNS record input for mistakes NameSilo would reject with a less helpful
     * error: no record type selected (NameSilo: "The rrtype field is required"), an empty
     * value, or non-ASCII characters in the value, such as curly quotes pasted from a
     * document (NameSilo: "Field Value contains invalid non-ASCII characters"). The value is
     * checked as it will be sent, after a TXT value's zone-file quotes and escapes are removed.
     *
     * @param array $post The submitted record
     * @return array Errors keyed by field, in Input::setErrors() format (empty if valid)
     */
    private function validateDnsInput(array $post)
    {
        $errors = [];
        $types = Configure::get('Namesilo.dns_records')['record_type']['options'] ?? [];
        $type = $post['record_type'] ?? '';
        // Also checked on update, where the type is not sent: the edit form is built for these types only
        // (e.g. it keeps an MX priority but has no SRV priority), so the views show Edit for them alone
        if (!is_string($type) || $type === '' || !array_key_exists($type, $types)) {
            $errors['record_type'] = ['required' => Language::_('Namesilo.!error.dns_record_type.required', true)];
        }

        // A quoted TXT value can decode to nothing ('""') or, through \DDD escapes, to any byte
        $value = $this->dnsValueFromPost($post);
        if ($value === '') {
            $errors['value'] = ['empty' => Language::_('Namesilo.!error.dns_value.empty', true)];
        } elseif (preg_match('/[^\x09\x20-\x7E]/', $value)) {
            $errors['value'] = ['ascii' => Language::_('Namesilo.!error.dns_value.ascii', true)];
        }

        return $errors;
    }

    /**
     * Fetches the DNS records for a domain in a consistent format
     *
     * @param NamesiloDomainsDns $dns The NameSilo DNS API command object
     * @param string $domain The domain to fetch records for
     * @param NamesiloApi|null $api The API object, to log the request and set an error when it fails
     *  (otherwise a failed request is treated as no records)
     * @return array A list of records, each including an "edit_host" key holding the host relative to the domain
     */
    private function getDnsRecords(NamesiloDomainsDns $dns, $domain, NamesiloApi $api = null)
    {
        $response = $dns->dnsListRecords(['domain' => $domain]);
        if ($api) {
            $this->processResponse($api, $response);
        }
        $records = $response->response(true);

        // Get a consistent format because XML parsing in PHP is inconsistent
        if (isset($records['resource_record']) && !is_array($records['resource_record'])) {
            $records['resource_record'] = (array) $records['resource_record'];
        } elseif (!isset($records['resource_record'])) {
            $records['resource_record'] = [];
        }

        // We are expecting a multidimensional array
        if ($this->isMultiArray($records['resource_record']) === false) {
            $records['resource_record'] = [0 => $records['resource_record']];
        }

        // Relative host used to pre-fill the edit form
        foreach ($records['resource_record'] as &$record) {
            if (is_array($record)) {
                $record['edit_host'] = $this->normalizeDnsHost($record['host'] ?? '', $domain);
            }
        }
        unset($record);

        return $records['resource_record'];
    }

    /**
     * Builds a standard BIND zone file (RFC 1035 section 5 master file format) from NameSilo DNS records
     *
     * @param string $domain The domain the records belong to
     * @param array $records A list of records as returned by getDnsRecords()
     * @return string The zone file contents
     */
    private function buildZoneFile($domain, array $records)
    {
        $lines = [
            '; Zone file for ' . $domain,
            '; Exported ' . gmdate('Y-m-d H:i:s') . ' UTC from NameSilo DNS',
            '; SOA and NS records are managed by NameSilo and are not included',
            '$ORIGIN ' . $domain . '.',
            '$TTL 7207',
            '',
        ];

        foreach ($records as $record) {
            if (!is_array($record) || empty($record['type'])) {
                continue;
            }

            $type = strtoupper($record['type']);
            $host = $this->normalizeDnsHost($record['host'] ?? '', $domain);
            $value = (string) ($record['value'] ?? '');

            switch ($type) {
                case 'A':
                case 'AAAA':
                    $data = $value;
                    break;
                case 'CNAME':
                    $data = $this->toAbsoluteDnsName($value, $domain);
                    break;
                case 'MX':
                    $data = (int) ($record['distance'] ?? 0) . ' ' . $this->toAbsoluteDnsName($value, $domain);
                    break;
                case 'TXT':
                    $data = $this->quoteTxtValue($value);
                    break;
                case 'SRV':
                    // NameSilo uses "weight:port:target" with the priority as the distance; the target host
                    // must be fully-qualified
                    $parts = $this->splitDnsValue($value);
                    $parts[] = $this->toAbsoluteDnsName(array_pop($parts), $domain);
                    $lines[] = '; SRV record exported as listed by NameSilo, check it before importing elsewhere';
                    $data = (int) ($record['distance'] ?? 0) . ' ' . implode(' ', $parts);
                    break;
                case 'CAA':
                    // NameSilo uses "flag:tag:value"; zone files quote the value (RFC 8659 section 4.1.1)
                    $parts = array_pad($this->splitDnsValue($value), 3, '');
                    $lines[] = '; CAA record exported as listed by NameSilo, check it before importing elsewhere';
                    $data = (int) $parts[0] . ' ' . $parts[1] . ' "' . addcslashes(trim($parts[2], '"'), '"\\') . '"';
                    break;
                default:
                    $lines[] = '; ' . $type
                        . ' record exported as listed by NameSilo, check it before importing elsewhere';
                    $data = trim(
                        (isset($record['distance']) && $record['distance'] != 0 ? $record['distance'] . ' ' : '')
                        . $value
                    );
            }

            $name = $host === '' ? '@' : $host;
            $lines[] = implode("\t", [$name, (int) ($record['ttl'] ?? 7207), 'IN', $type, $data]);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Splits a NameSilo SRV/CAA value into its three parts. NameSilo documents these as "X:Y:Z"
     * (SRV weight:port:target, CAA flag:tag:value); space-separated values are also accepted. Only the
     * first two separators split, so a CAA value such as "mailto:admin@example.com" stays intact.
     *
     * @param string $value The value as listed by NameSilo
     * @return array The parts of the value
     */
    private function splitDnsValue($value)
    {
        $value = trim($value);

        return preg_match('/\s/', $value) ? preg_split('/\s+/', $value, 3) : explode(':', $value, 3);
    }

    /**
     * Converts a host name into a fully-qualified zone file name (with a trailing dot)
     *
     * @param string $name The host name, e.g. "mail.example.com" or "@"
     * @param string $domain The domain the record belongs to
     * @return string The fully-qualified name, e.g. "mail.example.com."
     */
    private function toAbsoluteDnsName($name, $domain)
    {
        $name = trim($name);

        if ($name === '' || $name === '@') {
            return $domain . '.';
        }

        return substr($name, -1) === '.' ? $name : $name . '.';
    }

    /**
     * Formats a raw TXT value as one or more quoted zone file character-strings (RFC 1035 sections 3.3 and 5.1),
     * splitting values longer than 255 bytes and escaping quotes, backslashes and non-printable bytes
     *
     * @param string $value The raw TXT value
     * @return string The quoted value, e.g. "v=spf1 ~all"
     */
    private function quoteTxtValue($value)
    {
        if ($value === '') {
            return '""';
        }

        $strings = [];
        foreach (str_split($value, 255) as $chunk) {
            $strings[] = '"' . preg_replace_callback(
                '/[\\\\"]|[^\x20-\x7e]/',
                function ($char) {
                    return in_array($char[0], ['\\', '"']) ? '\\' . $char[0] : sprintf('\\%03d', ord($char[0]));
                },
                $chunk
            ) . '"';
        }

        return implode(' ', $strings);
    }

    /**
     * Returns the record value to send to NameSilo from the submitted record
     *
     * @param array $post The submitted record
     * @return string The value, with a TXT value converted by normalizeTxtValue()
     */
    private function dnsValueFromPost(array $post)
    {
        // The value is entered in a textarea; a line break is never valid inside a record value, and
        // wrapped SPF/DKIM values stay valid when their lines are joined with a space
        $value = is_string($post['value'] ?? null) ? $post['value'] : '';
        $value = trim(preg_replace('/\s*[\r\n]+\s*/', ' ', $value));

        return ($post['record_type'] ?? '') === 'TXT' ? $this->normalizeTxtValue($value) : $value;
    }

    private function getDnsFields($post, $fields)
    {
        $record_type = $post['record_type'] ?? '';

        $dns_fields = [
            'domain' => $fields->domain,
            'rrtype' => $record_type,
            'rrhost' => $this->normalizeDnsHost($post['host'] ?? '', $fields->domain),
            'rrvalue' => $this->dnsValueFromPost($post),
            'rrttl' => trim($post['ttl'] ?? ''),
        ];
        if (isset($post['record_id']) && !empty($post['record_id'])) {
            // dnsUpdateRecord identifies the record by rrid and does not accept a type change
            $dns_fields['rrid'] = $post['record_id'];
            unset($dns_fields['rrtype']);
        }
        // Priority 0 is valid for MX, and NameSilo applies a default of 10 when rrdistance is omitted
        if ($record_type == 'MX' && isset($post['distance']) && trim($post['distance']) !== '') {
            $dns_fields['rrdistance'] = trim($post['distance']);
        }

        return $dns_fields;
    }

    /**
     * Converts a TXT value written in zone-file syntax into the raw value NameSilo expects.
     * NameSilo stores quotes literally, so '"v=spf1 ~all"' would publish a record that begins
     * with a quote character and is ignored by SPF/DKIM checkers (RFC 1035 section 5.1 quotes
     * are delimiters, not data). Only values made up entirely of quoted strings are changed:
     * '"a" "b"' becomes 'ab' (split DKIM keys) and \" / \\ / \DDD escapes are decoded.
     * Anything else, e.g. 'say "hi"', is left as entered.
     *
     * @param string $value The TXT value as entered
     * @return string The TXT value to send to the API
     */
    private function normalizeTxtValue($value)
    {
        $value = trim($value);
        $string = '"(?:[^"\\\\]|\\\\.)*"';

        if (!preg_match('/^' . $string . '(?:\s+' . $string . ')*$/s', $value)) {
            return $value;
        }

        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/s', $value, $matches);

        return preg_replace_callback(
            '/\\\\(\d{3}|.)/s',
            function ($escape) {
                return strlen($escape[1]) === 3 ? chr((int) $escape[1] % 256) : $escape[1];
            },
            implode('', $matches[1])
        );
    }

    /**
     * Converts a DNS host as entered or as listed by NameSilo into the relative form the API expects
     * (e.g. "@", "example.com" and "" all mean the domain apex; "www.example.com" becomes "www")
     *
     * @param string $host The host to normalize
     * @param string $domain The domain the record belongs to
     * @return string The host relative to the domain, or an empty string for the apex
     */
    private function normalizeDnsHost($host, $domain)
    {
        $host = rtrim(strtolower(trim($host)), '.');
        $domain = strtolower($domain);

        if ($host === '@' || $host === $domain) {
            return '';
        }

        $suffix = '.' . $domain;
        if (substr($host, -strlen($suffix)) === $suffix) {
            return substr($host, 0, -strlen($suffix));
        }

        return $host;
    }

    /**
     * Handle updating settings
     *
     * @param string $view The view to use
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $get Any GET parameters
     * @param array $post Any POST parameters
     * @param array $files Any FILES parameters
     * @return string The string representing the contents of this tab
     */
    private function manageSettings(
        $view,
        $package,
        $service,
        array $get = null,
        array $post = null,
        array $files = null
    ) {
        $vars = new stdClass();

        // if the domain is pending transfer display a notice of such
        $checkDomainStatus = $this->checkDomainStatus($service, $package);
        if (isset($checkDomainStatus)) {
            return $checkDomainStatus;
        }

        $this->view = new View($view, 'default');
        // Load the helpers required for this view
        Loader::loadHelpers($this, ['Form', 'Html']);

        $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        $domains = new NamesiloDomains($api);
        $transfer = new NamesiloDomainsTransfer($api);

        // Determine if this service has access to epp_code
        $epp_code = $package->meta->epp_code ?? '0';

        $fields = $this->serviceFieldsToObject($service->fields);

        if (!empty($post)) {
            if (isset($post['resend_verification_email'])) {
                $response = $domains->emailVerification(['email' => $post['resend_verification_email']]);
                $this->processResponse($api, $response);
            } else {
                if ($epp_code && isset($post['registrar_lock'])) {
                    $LockAction = $post['registrar_lock'] == 'Yes' ? 'Lock' : 'Unlock';
                    $response = $domains->setRegistrarLock($LockAction, ['domain' => $fields->domain]);
                    $this->processResponse($api, $response);
                }

                if ($epp_code && isset($post['request_epp'])) {
                    $response = $transfer->getEpp(['domain' => $fields->domain]);
                    $this->processResponse($api, $response);
                    unset($post['request_epp']);
                    $this->setMessage(
                        'success',
                        Language::_(
                            'Namesilo.!success.epp_code_sent',
                            true
                        )
                    );
                }

                $vars = (object) $post;
            }
        }

        $info = $domains->getDomainInfo(['domain' => $fields->domain]);
        $info_response = $info->response();

        if (isset($info_response->locked)) {
            $vars->registrar_lock = $info_response->locked;
        }

        if (isset($info_response->contact_ids->registrant)) {
            $registrant_id = $info_response->contact_ids->registrant;
            $registrant_info = $domains->getContacts(['contact_id' => $registrant_id]);
            $registrant_email = $registrant_info->response()->contact->email;

            $registrant_verification = $domains->registrantVerificationStatus()->response(true);
            if ($registrant_verification) {
                if (!is_array($registrant_verification['email'])) {
                    $registrant_verification['email'] = [$registrant_verification['email']];
                }
                foreach ($registrant_verification['email'] as $key => $registrant) {
                    if (isset($registrant['email_address']) && $registrant['email_address'] == $registrant_email) {
                        $vars->registrant_verification_info = $registrant;
                    }
                }
            }
        }

        $this->view->set('epp_code', $epp_code);
        $this->view->set('vars', $vars);
        $this->view->setDefaultView(self::$defaultModuleView);

        return $this->view->fetch();
    }

    /**
     * Verifies that the provided domain name is available
     *
     * @param string $domain The domain to lookup
     * @param int $module_row_id The ID of the module row to fetch for the current module
     * @return bool True if the domain is available, false otherwise
     */
    public function checkAvailability($domain, $module_row_id = null)
    {
        $row = $this->getModuleRow($module_row_id);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');

        $domains = new NamesiloDomains($api);
        $result = $domains->check(['domains' => $domain]);
        $this->processResponse($api, $result);

        if ((self::$codes[$result->status()][1] ?? 'fail') == 'fail') {
            return false;
        }

        $responseXML = $result->responseXML();
        $xpath_result = $responseXML->xpath("//available/domain[text()='" . $domain . "']");

        if (empty($xpath_result)) {
            // The domain was not in the available element, its not available.
            return false;
        }

        $attributes = $xpath_result[0]->attributes();
        if (isset($attributes->premium) && $attributes->premium == '1') {
            $this->Input->setErrors(
                ['availability' => ['premium' => Language::_('Namesilo.!error.premium_domain', true, $domain)]]
            );

            return false;
        }

        return true;
    }

    /**
     * Verifies that the provided domain name(s) are available for transfer
     *
     * Blesta's order form calls this first as a bulk method with an array of domains,
     * then falls back to one call per domain. No errors are set here, since any error
     * would be shown on the order form; unavailable and premium domains just return false.
     *
     * @param string|array $domain The domain to lookup, or a list of domains to lookup
     * @param int $module_row_id The ID of the module row to fetch for the current module
     * @return bool|array True if the domain is available for transfer, false otherwise. If a list
     *  of domains was given, an array keyed by each domain with the same true/false value
     */
    public function checkTransferAvailability($domain, $module_row_id = null)
    {
        $domains = is_array($domain) ? array_values($domain) : [$domain];
        $details = $this->getTransferAvailability($domains, $module_row_id);

        $availability = [];
        foreach ($domains as $index => $name) {
            $availability[$name] = $details[$index]['available'] && !$details[$index]['premium'];
        }

        return is_array($domain) ? $availability : reset($availability);
    }

    /**
     * Fetches the transfer availability of the given domains from NameSilo
     *
     * @param array $domains A list of domains to lookup
     * @param int $module_row_id The ID of the module row to fetch for the current module
     * @param bool $set_errors True to set Input errors if the API request fails, false to only log it
     * @return array A list of results in the same order as $domains, each containing:
     *
     *  - available True if NameSilo listed the domain as transferable, false otherwise
     *  - premium True if NameSilo flagged the domain as premium, false otherwise
     *  - reason The reason given by NameSilo if the domain cannot be transferred
     *  - failed True if the API request for this domain failed, false otherwise
     */
    private function getTransferAvailability(array $domains, $module_row_id = null, $set_errors = false)
    {
        $default = ['available' => false, 'premium' => false, 'reason' => '', 'failed' => true];
        $results = array_fill(0, count($domains), $default);

        $row = $this->getModuleRow($module_row_id);
        if (!$row) {
            return $results;
        }
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        $command = new NamesiloDomains($api);

        // NameSilo returns domains in lowercase, so match them case-insensitively
        $normalized = [];
        foreach ($domains as $index => $domain) {
            $normalized[$index] = strtolower(trim((string) $domain));
        }

        // The API accepts up to 200 domains per request
        foreach (array_chunk($normalized, 200, true) as $chunk) {
            $result = $command->checkTransfer(['domains' => implode(',', array_unique($chunk))]);
            if ($set_errors) {
                $this->processResponse($api, $result);
            } else {
                $this->logRequest($api, $result);
            }

            $responseXML = $result->responseXML();
            if ((self::$codes[$result->status()][1] ?? 'fail') == 'fail' || !$responseXML) {
                continue;
            }

            // Collect the transferable domains and the reasons the others are not
            $available = [];
            foreach (($responseXML->xpath('//available/domain') ?: []) as $element) {
                $attributes = $element->attributes();
                $available[strtolower(trim((string) $element))] = isset($attributes->premium)
                    && $attributes->premium == '1';
            }

            $reasons = [];
            foreach (($responseXML->xpath('//unavailable/domain') ?: []) as $element) {
                $attributes = $element->attributes();
                $reasons[strtolower(trim((string) $element))] = isset($attributes->reason)
                    ? (string) $attributes->reason
                    : '';
            }

            foreach ($chunk as $index => $domain) {
                $results[$index] = [
                    'available' => array_key_exists($domain, $available),
                    'premium' => $available[$domain] ?? false,
                    'reason' => $reasons[$domain] ?? '',
                    'failed' => false
                ];
            }
        }

        return $results;
    }

    /**
     * Verifies if a domain of the provided TLD can be registered or transfer by the provided term
     *
     * @param string $tld The TLD to verify
     * @param int $term The term in which the domain name will be registered or transferred (in years)
     * @param bool $transfer True if the domains is going to be transferred, false otherwise (optional)
     * @return bool True if the term is valid for the current TLD
     */
    public function isValidTerm($tld, $term, $transfer = false)
    {
        if ($term > 10 || ($transfer && $term > 1)) {
            return false;
        }

        return true;
    }

    /**
     * Gets the domain registration date
     *
     * @param stdClass $service The service belonging to the domain to lookup
     * @param string $format The format to return the registration date in
     * @return string The domain registration date in UTC time in the given format
     * @see Services::get()
     */
    public function getRegistrationDate($service, $format = 'Y-m-d H:i:s')
    {
        Loader::loadHelpers($this, ['Date']);

        $domain = $this->getServiceDomain($service);
        $module_row_id = $service->module_row_id ?? null;

        $row = $this->getModuleRow($module_row_id);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');

        $domains = new NamesiloDomains($api);
        $result = $domains->getDomainInfo(['domain' => $domain]);
        $this->processResponse($api, $result);

        if ((self::$codes[$result->status()][1] ?? 'fail') == 'fail') {
            return false;
        }

        $response = $result->response();

        return isset($response->created)
            ? $this->Date->format(
                $format,
                $response->created
            )
            : false;
    }

    /**
     * Gets the domain expiration date
     *
     * @param stdClass $service The service belonging to the domain to lookup
     * @param string $format The format to return the expiration date in
     * @return string The domain expiration date in UTC time in the given format
     * @see Services::get()
     */
    public function getExpirationDate($service, $format = 'Y-m-d H:i:s')
    {
        Loader::loadHelpers($this, ['Date']);

        $domain = $this->getServiceDomain($service);
        $module_row_id = $service->module_row_id ?? null;

        $row = $this->getModuleRow($module_row_id);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');

        $domains = new NamesiloDomains($api);
        $result = $domains->getDomainInfo(['domain' => $domain]);
        $this->processResponse($api, $result);

        if ((self::$codes[$result->status()][1] ?? 'fail') == 'fail') {
            return false;
        }

        $response = $result->response();

        return isset($response->expires)
            ? $this->Date->format(
                $format,
                $response->expires
            )
            : false;
    }

    /**
     * Gets the domain name from the given service
     *
     * @param stdClass $service The service from which to extract the domain name
     * @return string The domain name associated with the service
     */
    public function getServiceDomain($service)
    {
        if (isset($service->fields)) {
            foreach ($service->fields as $service_field) {
                if ($service_field->key == 'domain') {
                    return $service_field->value;
                }
            }
        }

        return $this->getServiceName($service);
    }

    /**
     * Get a list of the TLDs supported by the registrar module
     *
     * @param int $module_row_id The ID of the module row to fetch for the current module
     * @return array A list of all TLDs supported by the registrar module
     */
    public function getTlds($module_row_id = null)
    {
        $row = $this->getModuleRow($module_row_id);
        $row = !empty($row) ? $row : $this->getModuleRows()[0];

        // Fetch the TLDs results from the cache, if they exist
        $cache = Cache::fetchCache(
            'tlds',
            Configure::get('Blesta.company_id') . DS . 'modules' . DS . 'namesilo' . DS
        );

        if ($cache) {
            return safe_unserialize(base64_decode($cache));
        }

        // Fetch namesilo TLDs
        $tlds = [];

        if (empty($row)) {
            return $tlds;
        }

        $this->log('getPrices', serialize(['user' => $row->meta->user]), 'input', true);

        $result = $this->getApi(
            $row->meta->user,
            $row->meta->key,
            $row->meta->sandbox == 'true'
        )->submit('getPrices');

        $this->log('getPrices', $result->raw(), 'output', !empty($result->response()));

        if (!$result->response()) {
            return [];
        }

        foreach ($result->response() as $tld => $v) {
            if (!is_object($v)) {
                continue;
            }
            $tlds[] = '.' . $tld;
        }

        // Save the TLDs results to the cache
        if (count($tlds) > 0) {
            if (Configure::get('Caching.on') && is_writable(CACHEDIR)) {
                try {
                    Cache::writeCache(
                        'tlds',
                        base64_encode(serialize($tlds)),
                        strtotime(Configure::get('Blesta.cache_length')) - time(),
                        Configure::get('Blesta.company_id') . DS . 'modules' . DS . 'namesilo' . DS
                    );
                } catch (\Throwable $e) {
                    // Write to cache failed, so disable caching
                    Configure::set('Caching.on', false);
                }
            }
        }

        return $tlds;
    }

    /**
     * Get a list of the TLD prices
     *
     * @param int $module_row_id The ID of the module row to fetch for the current module
     * @return array A list of all TLDs and their pricing
     *    [tld => [currency => [year# => ['register' => price, 'transfer' => price, 'renew' => price]]]]
     */
    public function getTldPricing($module_row_id = null)
    {
        return $this->getFilteredTldPricing($module_row_id);
    }

    /**
     * Get a filtered list of the TLD prices
     *
     * @param int $module_row_id The ID of the module row to fetch for the current module
     * @param array $filters A list of criteria by which to filter fetched pricings including but not limited to:
     *
     *  - tlds A list of tlds for which to fetch pricings
     *  - currencies A list of currencies for which to fetch pricings
     *  - terms A list of terms for which to fetch pricings
     * @return array A list of all TLDs and their pricing
     *    [tld => [currency => [year# => ['register' => price, 'transfer' => price, 'renew' => price]]]]
     */
    public function getFilteredTldPricing($module_row_id = null, $filters = [])
    {
        $this->setModuleRow($this->getModuleRow($module_row_id));
        $tld_prices = $this->getPrices();
        $tld_yearly_prices = [];
        foreach ($tld_prices as $tld => $currency_prices) {
            $tld_yearly_prices[$tld] = [];
            foreach ($currency_prices as $currency => $prices) {
                $tld_yearly_prices[$tld][$currency] = [];
                foreach (range(1, 10) as $years) {
                    // Filter by 'terms'
                    if (isset($filters['terms']) && !in_array($years, $filters['terms'])) {
                        continue;
                    }

                    // NameSilo's registration price is only for the first year (it is often a
                    // promotional rate); any additional years of a multi-year registration are
                    // charged at the renewal price
                    $tld_yearly_prices[$tld][$currency][$years] = [
                        'register' => $prices->registration + $prices->renew * ($years - 1),
                        'transfer' => $prices->transfer * $years,
                        'renew' => $prices->renew * $years
                    ];
                }
            }
        }

        return $tld_yearly_prices;
    }

    /**
     * Builds and returns the rules required to add/edit a module row
     *
     * @param array $vars An array reference of key/value data pairs
     * @return array An array of Input rules suitable for Input::setRules()
     */
    private function getRowRules(&$vars)
    {
        return [
            'user' => [
                'valid' => [
                    'rule' => 'isEmpty',
                    'negate' => true,
                    'message' => Language::_('Namesilo.!error.user.valid', true)
                ]
            ],
            'key' => [
                'valid' => [
                    'last' => true,
                    'rule' => 'isEmpty',
                    'negate' => true,
                    'message' => Language::_('Namesilo.!error.key.valid', true)
                ],
                'valid_connection' => [
                    'rule' => [
                        [$this, 'validateConnection'],
                        $vars['user'],
                        $vars['sandbox'] ?? 'false'
                    ],
                    'message' => Language::_('Namesilo.!error.key.valid_connection', true)
                ]
            ],
            'portfolio' => [
                'valid' => [
                    'rule' => [
                        [$this, 'validatePortfolio'],
                        $vars['key'],
                        $vars['user'],
                        $vars['sandbox'] ?? 'false'
                    ],
                    'message' => Language::_('Namesilo.!error.portfolio.valid_portfolio', true)
                ]
            ],
            'payment_id' => [
                'valid' => [
                    'rule' => ['matches', '/^[\s\d]*$/'],
                    'message' => Language::_('Namesilo.!error.payment_id.valid_format', true)
                ]
            ]
        ];
    }

    /**
     * Validates that the given connection details are correct by attempting to check the availability of a domain
     *
     * @param string $key The API key
     * @param string $user The API user
     * @param string $sandbox "true" if this is a sandbox account, false otherwise
     * @return bool True if the connection details are valid, false otherwise
     */
    public function validateConnection($key, $user, $sandbox)
    {
        $api = $this->getApi($user, $key, $sandbox == 'true');
        $domains = new NamesiloDomains($api);
        $response = $domains->check(['domains' => 'example.com']);
        $this->processResponse($api, $response);

        return true;
    }

    /**
     * Validates the portfolio is valid
     *
     * @param string $portfolio The portfolio name
     * @param string $key The API key
     * @param string $user The API user
     * @param string $sandbox 'true' or 'false', whether to use the sandbox API
     * @return bool True if the portfolio is valid, or false otherwise
     */
    public function validatePortfolio($portfolio, $key, $user, $sandbox)
    {
        $api = $this->getApi($user, $key, $sandbox == 'true');
        $domains = new NamesiloDomains($api);
        $response = $domains->portfolioList();
        $this->processResponse($api, $response);
        $response = $response->response();

        if ($response && isset($response->portfolios->name) && !is_array($response->portfolios->name)) {
            $response->portfolios->name = [$response->portfolios->name];
        }

        if (isset($response->portfolios->name)) {
            if (!in_array($portfolio, $response->portfolios->name) && $portfolio) {
                return false;
            }
        }

        return true;
    }

    /**
     * Loads the given API command class
     *
     * @param string $command The name of the command to load
     * @param int $module_row_id The ID of the module row which provides credentials for initializing the API
     * @param bool $force_new True to force a new instance of the API, false by default
     * @return mixed The API command object
     */
    private function loadApiCommand($command, $module_row_id, $force_new = false)
    {
        $full_command_class = 'Namesilo' . $command;

        if (!$this->api || $force_new) {
            $row = $this->getModuleRow($module_row_id);
            $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        }

        return new $full_command_class($this->api);
    }

    /**
     * Initializes the NamesiloApi and returns an instance of that object
     *
     * @param string $user The user to connect as
     * @param string $key The key to use when connecting
     * @param bool $sandbox Whether or not to process in sandbox mode (for testing)
     * @param string $username The username to execute an API command using
     * @param bool $batch use API batch mode
     * @return NamesiloApi The NamesiloApi instance
     */
    public function getApi($user = null, $key = null, $sandbox = true, $username = null, $batch = false)
    {
        Loader::load(__DIR__ . DS . 'apis' . DS . 'namesilo_api.php');

        if (empty($user) || empty($key)) {
            if (($row = $this->getModuleRow())) {
                $user = $row->meta->user;
                $key = $row->meta->key;
                $sandbox = $row->meta->sandbox;
            }
        }

        $this->api = new NamesiloApi($user, $key, $sandbox, $username, $batch);
        return $this->api;
    }

    /**
     * Process API response, setting an errors, and logging the request
     *
     * @param NamesiloApi $api The Namesilo API object
     * @param NamesiloResponse $response The Namesilo API response object
     */
    private function processResponse(NamesiloApi $api, NamesiloResponse $response)
    {
        $this->logRequest($api, $response);

        $status = $response->status();

        // Set errors if non-200 http code
        if ($api->httpcode != 200) {
            $this->Input->setErrors(['errors' => ['API returned non-200 HTTP code']]);
        }

        // Set errors, if any
        if ((self::$codes[$status][1] ?? 'fail') == 'fail') {
            $errors = $response->errors() ? $response->errors() : ['Internal Server Error'];
            $this->Input->setErrors(['errors' => (array) $errors]);
        }
    }

    /**
     * Logs the API request
     *
     * @param NamesiloApi $api The Namesilo API object
     * @param NamesiloResponse $response The Namesilo API response object
     */
    private function logRequest(NamesiloApi $api, NamesiloResponse $response)
    {
        $last_request = $api->lastRequest();
        $url = substr($last_request['url'], 0, strpos($last_request['url'], '?')) . ' (' . $api->getUser() . ')';

        $this->log($url, serialize($last_request['args']), 'input', true);
        $this->log(
            $url,
            serialize($response->response()),
            'output',
            (self::$codes[$response->status()][1] ?? 'fail') == 'success'
        );
    }

    /**
     * Returns the TLD of the given domain
     *
     * @param string $domain The domain to return the TLD from
     * @param stdClass module row object
     * @return string The TLD of the domain
     */
    private function getTld($domain, $row = null)
    {
        return $this->findTld($domain);
    }

    /**
     * Formats a phone number for Namesilo
     *
     * @param string $number The phone number
     * @param string $country The ISO 3166-1 alpha2 country code
     * @return string +1.NSN for US/CA, +CC.NSN for every other
     *  country, or an empty string if no number was given
     */
    private function formatPhone($number, $country)
    {
        if (!isset($this->Contacts)) {
            Loader::loadModels($this, ['Contacts']);
        }

        $number = trim((string) $number);
        if ($number === '') {
            return '';
        }

        $phone = $this->Contacts->intlNumber($number, $country, '.');

        if (in_array($country, ['US', 'CA'])) {
            $phone_parts = explode('.', $phone, 2);

            return '+1.' . substr(preg_replace('/[^0-9]+/', '', $phone_parts[1] ?? $phone), -10);
        }

        // Outside US/CA, Namesilo requires the +CC.NSN format
        if (preg_match('/^\+[0-9]+\.[0-9]+$/', $phone)) {
            return $phone;
        }

        // Contacts::intlNumber() returns the number unformatted when the country has no calling
        // code, or when the number carries a "+" prefix for a different country. Rebuild +CC.NSN
        // from the digits, keeping the number's own calling code when it is a recognized one
        Configure::load('i18');
        $calling_codes = array_map(
            function ($code) {
                return preg_replace('/[^0-9]+/', '', $code);
            },
            (array) Configure::get('i18.calling_codes')
        );
        $digits = preg_replace('/[^0-9]+/', '', $number);
        $prefix = $calling_codes[$country] ?? '';

        if (substr($number, 0, 1) == '+') {
            for ($length = 3; $length >= 1; $length--) {
                if (in_array(substr($digits, 0, $length), $calling_codes, true)) {
                    $prefix = substr($digits, 0, $length);
                    $digits = substr($digits, $length);
                    break;
                }
            }
        }

        return ($prefix === '' || $digits === '') ? '' : '+' . $prefix . '.' . $digits;
    }

    /**
     * Formats the state and phone of a set of Namesilo contact fields
     *
     * @param array $fields The contact fields keyed by Namesilo parameter name (st, ph, ct, ...)
     * @return array The contact fields with st and ph formatted for Namesilo
     */
    private function formatContactFields(array $fields)
    {
        $country = strtoupper(trim((string) ($fields['ct'] ?? '')));
        if ($country === '') {
            return $fields;
        }

        if (array_key_exists('st', $fields)) {
            $fields['st'] = $this->formatState($fields['st'], $country);
        }
        if (array_key_exists('ph', $fields)) {
            $fields['ph'] = $this->formatPhone($fields['ph'], $country);
        }

        return $fields;
    }

    /**
     * Formats a state/province for Namesilo
     *
     * Namesilo accepts alphabetic ISO 3166-2 subdivision codes and plain ASCII state names, but
     * rejects codes containing digits as well as names containing non-ASCII characters or
     * punctuation (including the bracketed alternate names in the states table).
     *
     * @param string $state The ISO 3166-2 subdivision code, or a state name
     * @param string $country The ISO 3166-1 alpha2 country code
     * @return string The state reduced to ASCII letters and spaces; subdivision codes containing
     *  digits are first resolved to the state name (outside US/CA)
     */
    private function formatState($state, $country)
    {
        $state = trim((string) $state);
        $name = $state;

        // Outside US/CA, resolve subdivision codes containing digits to the state name
        if (!in_array($country, ['US', 'CA']) && preg_match('/[0-9]/', $name)) {
            if (!isset($this->States)) {
                Loader::loadModels($this, ['States']);
            }

            $name = $this->States->get($country, $name)->name ?? $name;
        }

        // Drop bracketed alternate names, e.g. "Abu Z¸aby [Abu Dhabi]"
        $name = preg_replace('/\[[^\]]*\]/', '', $name);

        // Transliterate to ASCII
        if (class_exists('Normalizer')) {
            $normalized = Normalizer::normalize($name, Normalizer::FORM_D);
            if ($normalized !== false) {
                $name = preg_replace('/\p{Mn}+/u', '', $normalized);
            }
        }
        if (function_exists('iconv')) {
            $name = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name;
        }

        // Keep only letters and spaces
        $name = trim(preg_replace('/[^A-Za-z]+/', ' ', $name));

        return $name !== '' ? $name : $state;
    }

    /**
     * Validates nameservers and shows alert if not using default nameservers
     *
     * @param string $domain The domain name
     * @param int|null $module_row_id The module row ID
     * @return void
     */
    private function validateAndAlertNameservers($domain, $module_row_id = null)
    {
        $nameservers = $this->getDomainNameServers($domain, $module_row_id);
        $current_nameservers = array_filter(array_map(function ($nameserver) {
            return $nameserver['url'] ?? null;
        }, $nameservers));

        $required_nameservers_count = count(array_intersect($this->nameservers, $current_nameservers));

        if ($required_nameservers_count !== count($current_nameservers) || $required_nameservers_count < 2) {
            $this->setMessage('notice', Language::_('Namesilo.notice.default_nameservers', true));
        }
    }

    /**
     * Retrieves the domain status view
     *
     * @param stdClass $service An stdClass object representing the service
     * @param stdClass $package An stdClass object representing the package
     * @return null|string The domain status view if available, otherwise void
     */
    private function checkDomainStatus($service, $package)
    {
        $fields = $this->serviceFieldsToObject($service->fields);
        $row = $this->getModuleRow($service->module_row_id ?? $package->module_row);
        $api = $this->getApi($row->meta->user, $row->meta->key, $row->meta->sandbox == 'true');
        $domains = new NamesiloDomains($api);
        $domain_info = $domains->getDomainInfo(['domain' => $fields->domain])->response();

        if (isset($domain_info->code) && $domain_info->code != 300) {
            $transfer = new NamesiloDomainsTransfer($api);
            $transfer_info = $transfer->getStatus(['domain' => $fields->domain])->response();

            if (isset($transfer_info->code) && $transfer_info->code == 300) {
                $this->view = new View('transferstatus', 'default');
                $this->view->setDefaultView(self::$defaultModuleView);
                $this->view->set('transferstatus', $transfer_info);
                Loader::loadHelpers($this, ['Form', 'Html']);

                return $this->view->fetch();
            }
        }
    }

    /**
     * Retrieves renew data information
     *
     * @param int $service_id The ID of the service
     * @param NamesiloApi $api_object An instance of the API
     * @return array An array of key/value pairs representing the renew data information
     */
    private function getRenewInfo($service_id, $api_object)
    {
        $vars = [];

        $service = $this->Services->get($service_id);
        $api_response = $api_object->getDomainInfo(
            [
                'domain' => $service->name
            ]
        )->response();

        if ($api_response->code != 300) {
            $vars = [
                'domain' => $service->name,
                'error' => [
                    'code' => $api_response->code,
                    'detail' => $api_response->detail
                ]
            ];

            return $vars;
        } elseif (strtotime($api_response->expires) < 946706400) {
            $vars = [
                'domain' => $service->name,
                'error' => [
                    'code' => $api_response->code,
                    'detail' => $api_response->expires . 'expires date from the API cannot possibly be valid'
                ]
            ];

            return $vars;
        }

        $date_renews = new DateTime($service->date_renews);
        $expires = new DateTime($api_response->expires);

        $client = $this->Clients->get($service->client_id);
        $suspend_days =
            $this->ClientGroups->getSetting($client->client_group_id, 'suspend_services_days_after_due')->value;

        // take into account suspension threshold and a 3 day buffer
        $target_date_obj = $expires->modify('- ' . (3 + $suspend_days) . ' days');
        $target_date = $target_date_obj->format('Y-m-d H:i:s');

        $diff = $date_renews->diff($target_date_obj)->format('%a');
        if ($diff > 0) {
            // Highlight if its greater than 90 days
            $highlight = $diff >= 90;
            $vars = [
                'service_id' => $service_id,
                'domain' => $service->name,
                'date_before' => $date_renews->format('Y-m-d H:i:s'),
                'date_after' => $target_date,
                'error' => false,
                'checked' => !$highlight,
                'highlight' => $highlight
            ];
        }

        return $vars;
    }

    /**
     * Retrieves all the Namesilo prices
     *
     * @param array $filters A list of criteria by which to filter fetched pricings including but not limited to:
     *
     *  - tlds A list of tlds for which to fetch pricings
     *  - currencies A list of currencies for which to fetch pricings
     * @return array An array containing all the TLDs with their respective prices
     */
    protected function getPrices(array $filters = [])
    {
        // Fetch the TLDs results from the cache, if they exist
        $cache = Cache::fetchCache(
            'tlds_prices',
            Configure::get('Blesta.company_id') . DS . 'modules' . DS . 'namesilo' . DS
        );

        if ($cache) {
            // Stored as JSON: Blesta's safe_unserialize() refuses objects, so a serialized
            // response came back as __PHP_Incomplete_Class and left the prices empty
            $cached_result = json_decode(base64_decode($cache));
            if (isset($cached_result->detail) && $cached_result->detail == 'success') {
                $result = $cached_result;
            }
        }

        Loader::loadModels($this, ['Currencies']);

        if (!isset($result)) {
            $row = $this->getRow();
            $api = $this->getApi(
                $row->meta->user,
                $row->meta->key,
                $row->meta->sandbox == 'true'
            );
            $result = $api->submit('getPrices')->response();

            // Save the TLDs results to the cache
            if (
                Configure::get('Caching.on') && is_writable(CACHEDIR)
                && isset($result->detail) && $result->detail == 'success'
            ) {
                try {
                    Cache::writeCache(
                        'tlds_prices',
                        base64_encode(json_encode($result)),
                        strtotime(Configure::get('Blesta.cache_length')) - time(),
                        Configure::get('Blesta.company_id') . DS . 'modules' . DS . 'namesilo' . DS
                    );
                } catch (\Throwable $e) {
                    // Write to cache failed, so disable caching
                    Configure::set('Caching.on', false);
                }
            }
        }

        $tlds = [];
        if (isset($result->detail) && $result->detail == 'success') {
            $tlds = (array) $result;
            unset($tlds['code']);
            unset($tlds['detail']);
        }

        // Get all currencies
        $currencies = $this->Currencies->getAll(Configure::get('Blesta.company_id'));

        // Convert namesilo prices to all currencies
        $pricing = [];

        foreach ($tlds as $tld => $tld_pricing) {
            $tld = '.' . trim($tld, '.');

            // Filter by 'tlds'
            if (isset($filters['tlds']) && !in_array($tld, $filters['tlds'])) {
                continue;
            }

            foreach ($currencies as $currency) {
                // Filter by 'currencies'
                if (isset($filters['currencies']) && !in_array($currency->code, $filters['currencies'])) {
                    continue;
                }

                $pricing[$tld][$currency->code] = (object) [
                    'registration' => $this->Currencies->convert(
                        is_scalar($tld_pricing->registration) ? $tld_pricing->registration : 0,
                        'USD',
                        $currency->code,
                        Configure::get('Blesta.company_id')
                    ),
                    'transfer' => $this->Currencies->convert(
                        is_scalar($tld_pricing->transfer) ? $tld_pricing->transfer : 0,
                        'USD',
                        $currency->code,
                        Configure::get('Blesta.company_id')
                    ),
                    'renew' => $this->Currencies->convert(
                        is_scalar($tld_pricing->renew) ? $tld_pricing->renew : 0,
                        'USD',
                        $currency->code,
                        Configure::get('Blesta.company_id')
                    )
                ];
            }
        }

        return $pricing;
    }

    /**
     * Retrieves all the Namesilo module rows
     *
     * @return array An array containing all the module rows
     */
    private function getRows()
    {
        Loader::loadModels($this, ['ModuleManager']);

        $module_rows = [];
        $modules = $this->ModuleManager->getInstalled();

        foreach ($modules as $module) {
            $module_data = $this->ModuleManager->get($module->id);

            foreach ($module_data->rows as $module_row) {
                if (isset($module_row->meta->namesilo_module)) {
                    $module_rows[] = $module_row;
                }
            }
        }

        return $module_rows;
    }

    /**
     * Retrieves the Namesilo module row
     *
     * @return null|stdClass An stdClass object representing the module row if found, otherwise void
     */
    private function getRow()
    {
        $module_rows = $this->getRows();

        return $module_rows[0] ?? null;
    }

    /**
     * Check if array is multidimensional
     *
     * @return bool true|false
     */
    private function isMultiArray(array $array)
    {
        rsort($array);

        return isset($array[0]) && is_array($array[0]);
    }
}
