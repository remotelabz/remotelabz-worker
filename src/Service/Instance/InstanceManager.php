<?php

namespace App\Service\Instance;

use App\Bridge\Network\IPTables\IPTables;
use App\Bridge\Network\IPTables\Rule;
use App\Bridge\Network\IPTools;
use App\Bridge\Network\OVS;
use App\Bridge\Network\TCTools;
use App\Exception\BadDescriptorException;
use ErrorException;
use App\Service\Instance\LogDispatcher;
use Psr\Log\LoggerInterface;
use Remotelabz\Message\Message\InstanceLogMessage;
use Remotelabz\Message\Message\InstanceStateMessage;
use Remotelabz\Message\Message\InstanceActionMessage;
use Remotelabz\NetworkBundle\Entity\Network;
use Remotelabz\NetworkBundle\Entity\IP;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Process\Process;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use App\Service\SshService;

class InstanceManager extends AbstractController
{
    private const QEMU_NETWORK_CARD_TYPES = ['e1000', 'e1000e', 'virtio-net-pci', 'rtl8139', 'vmxnet3'];
    private const QEMU_MINIMUM_NETWORK_INTERFACES_MAX = 64;

    /**
     * Global iptables chain holding the lab-to-lab sharing rules (shared labs).
     */
    public const SHARED_CHAIN = 'shared_forward';

    protected $kernel;
    protected $logger;
    protected $params;
    protected $front_ip;
    protected $server_ssh;
    protected $pdu_api_login;
    protected $pdu_api_password;
    private $sshPublicKey;
    private $sshPrivateKey;
    private $sshUser;
    private $sshPasswd;
    private SshService $sshService;
    private $install_directory;

    public function __construct(
        LogDispatcher $logger,
        KernelInterface $kernel,
        ParameterBagInterface $params,
        SshService $sshService,
        string $front_ip,
        string $server_ssh,
        string $pdu_api_login,
        string $pdu_api_password,
        string $sshPublicKey,
        string $sshPrivateKey,
        string $sshUser,
        string $sshPasswd,
        string $install_directory
        
    ) {
        $this->kernel = $kernel;
        $this->logger = $logger;
        $this->params = $params;
        $this->front_ip = $front_ip;
        $this->server_ssh = $server_ssh;
        $this->pdu_api_login = $pdu_api_login;
        $this->pdu_api_password = $pdu_api_password;
        $this->sshPublicKey=$sshPublicKey;
        $this->sshPrivateKey=$sshPrivateKey;
        $this->sshUser=$sshUser;
        $this->sshPasswd=$sshPasswd;
        $this->sshService=$sshService;
        $this->install_directory=$install_directory;
    }

    public function createLabInstance(string $descriptor, string $uuid) {
        /** @var array $labInstance */
        $labInstance = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);

        //$this->logger->debug("from_export ? :".$labInstance['from_export']);
        if (!is_array($labInstance)) {
            // invalid json
            $this->logger->error("Invalid JSON was provided!", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);
            throw new BadDescriptorException($labInstance);
        }

        if ($labInstance["lab"]["virtuality"] == 1) {
            try {
                $bridgeName = $labInstance['bridgeName'];
            } catch (ErrorException $e) {
                $this->logger->error("Bridge name is missing!", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);
                throw new BadDescriptorException($labInstance, "", 0, $e);
            }
    
            // OVS
            if (!IPTools::networkInterfaceExists($bridgeName)) {
                $this->logger->debug("Bridge doesn't exists. Creating bridge for lab instance.", InstanceLogMessage::SCOPE_PRIVATE, [
                    'bridgeName' => $bridgeName,
                    'instance' => $labInstance['uuid']
                ]);
                OVS::bridgeAdd($bridgeName, true);
            } else {
                $this->logger->debug("Bridge already exists. Skipping bridge creation for lab instance.", InstanceLogMessage::SCOPE_PRIVATE, [
                    'bridgeName' => $bridgeName,
                    'instance' => $labInstance['uuid']
                ]);
            }

            // OVS drops BPDUs by default: forward them so layer 2 protocols
            // (e.g. STP on a virtual switch) work inside the lab. Applied to
            // existing bridges too, so labs created before this setting get it.
            OVS::bridgeSetForwardBpdu($bridgeName);
        }
       
        $result=array("state"=> InstanceStateMessage::STATE_CREATED, "uuid"=> $uuid, "options" => null);
        return $result;
    }

    public function deleteLabInstance(string $descriptor, string $uuid) {
        /** @var array $labInstance */
        $result=null;
        $labInstance = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);

        if (!is_array($labInstance)) {
            // invalid json
            $this->logger->error("Invalid JSON was provided!", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);
            throw new BadDescriptorException($labInstance);
        }
        //$this->logger->debug("Lab instance to deleted : ", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);
        $this->logger->info("Lab instance to delete: ".$labInstance["uuid"], InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance["uuid"]]);

        try {
            $bridgeName = $labInstance['bridgeName'];
        } catch (ErrorException $e) {
            $this->logger->error("Bridge name is missing!", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);
            throw new BadDescriptorException($labInstance, "", 0, $e);
        }

        // OVS
        OVS::bridgeDelete($bridgeName, true);

        // Iptable
        $rule=Rule::create()
                ->setJump($labInstance['bridgeName']."_forward");
        if (IPTables::exists(IPTables::CHAIN_FORWARD,$rule)) {
            IPTables::delete(
                    IPTables::CHAIN_FORWARD,
                    $rule
                );
        }

        $rule=Rule::create()
                ->setJump($labInstance['bridgeName']."_input");
        if (IPTables::exists(IPTables::CHAIN_INPUT,$rule)) {
            IPTables::delete(
                    IPTables::CHAIN_INPUT,
                    $rule
                );
        }

        $rule=Rule::create()
                ->setJump($labInstance['bridgeName']."_output");
        if (IPTables::exists(IPTables::CHAIN_OUTPUT,$rule)) {
            IPTables::delete(
                    IPTables::CHAIN_OUTPUT,
                    $rule
                );
        }

        IPTables::delete_chain($labInstance['bridgeName']."_forward");
        IPTables::delete_chain($labInstance['bridgeName']."_input");
        IPTables::delete_chain($labInstance['bridgeName']."_output");

        // Remove the per-lab FORWARD rules installed when the lab is isolated but
        // still reachable from the VPN (see disconnectFromInternet) : the isolation
        // DROP rule and the two VPN ACCEPT rules. They reference the bridge name,
        // so they must not outlive the bridge (the name could be reused).
        $blockRule = Rule::create()
            ->setInInterface($bridgeName)
            ->setJump('DROP');
        if (IPTables::exists(IPTables::CHAIN_FORWARD, $blockRule)) {
            IPTables::delete(IPTables::CHAIN_FORWARD, $blockRule);
        }

        $vpnNetworkCidr = $this->getVpnNetworkCidr();
        if ($vpnNetworkCidr !== null) {
            $vpnToLabRule = Rule::create()
                ->setSource($vpnNetworkCidr)
                ->setOutInterface($bridgeName)
                ->setJump('ACCEPT');
            if (IPTables::exists(IPTables::CHAIN_FORWARD, $vpnToLabRule)) {
                IPTables::delete(IPTables::CHAIN_FORWARD, $vpnToLabRule);
            }

            $labToVpnRule = Rule::create()
                ->setInInterface($bridgeName)
                ->setDestination($vpnNetworkCidr)
                ->setJump('ACCEPT');
            if (IPTables::exists(IPTables::CHAIN_FORWARD, $labToVpnRule)) {
                IPTables::delete(IPTables::CHAIN_FORWARD, $labToVpnRule);
            }
        }

        // Remove the per-lab policy routing (ip rules + table 4 return route). Only
        // the lab-specific entries are removed ; the shared table 4 routes (data
        // network, default gateway) are left in place for the other labs.
        if (isset($labInstance['network']['ip']['addr'], $labInstance['network']['netmask']['addr'])) {
            $labNetworkCidr = (string) new Network(
                $labInstance['network']['ip']['addr'],
                $labInstance['network']['netmask']['addr']
            );

            if (IPTools::ruleExists('from ' . $labNetworkCidr, 'lookup 4')) {
                IPTools::ruleDelete('from ' . $labNetworkCidr, 'lookup 4');
            }
            if (IPTools::ruleExists('to ' . $labNetworkCidr, 'lookup 4')) {
                IPTools::ruleDelete('to ' . $labNetworkCidr, 'lookup 4');
            }
            if (IPTools::routeExists($labNetworkCidr . ' dev ' . $bridgeName, 4)) {
                IPTools::routeDelete($labNetworkCidr . ' dev ' . $bridgeName, 4);
            }
        }

        try {
            $labUser = $labInstance['owner']['uuid'];
            $ownedBy = $labInstance['ownedBy'];
            $labInstanceUuid = $labInstance['uuid'];
        } catch (ErrorException $e) {
            throw new BadDescriptorException($labInstance, "", 0, $e);
        }

        $instancePath = $this->kernel->getProjectDir() . "/instances";
        $instancePath .= ($ownedBy === 'group') ? '/group' : '/user';
        $instancePath .= '/' . $labUser;
        $instancePath .= '/' . $labInstanceUuid;

        if (file_exists($instancePath)) {
            $filesystem = new Filesystem();
            $filesystem->remove($instancePath);
        }
        $error=false;
        foreach ($labInstance["deviceInstances"] as $deviceInstance){
            //$this->logger->debug("Device instance to delete : ", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $deviceInstance]);
            $this->logger->info("Device instance to delete : ".$deviceInstance["uuid"], InstanceLogMessage::SCOPE_PRIVATE,["instance" => $deviceInstance["uuid"]]);

            if ($deviceInstance['device']['hypervisor']['name'] === 'qemu') {
                $result=$this->stop_device_qemu($deviceInstance["uuid"],$deviceInstance,$labInstance);
                //$this->qemu_delete($deviceInstance["operatingSystem"]["image"]);
                //Have to test if the imagename is an url or a filename
                $this->qemu_delete($deviceInstance["uuid"],$this->kernel->getProjectDir()."/instances/user/".$deviceInstance["owner"]["uuid"]."/".basename($deviceInstance["device"]["operatingSystem"]["image"]));
            } elseif ($deviceInstance['device']['hypervisor']['name'] === 'lxc' && $this->lxc_exist($deviceInstance["uuid"])) {
                $result=$this->stop_device_lxc($deviceInstance["uuid"],$deviceInstance,$labInstance);
                $this->lxc_destroy($deviceInstance["uuid"]);
            }

            /*if ($deviceInstance["device"]["hypervisor"]["name"]==="lxc" && $this->lxc_exist($deviceInstance["uuid"])) 
            {
                $this->logger->debug("Device instance to deleted is an LXC container : ", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);
                
                $result=$this->lxc_stop($deviceInstance["uuid"]);
                

                if ($result['state']===InstanceStateMessage::STATE_STOPPED)
                    $this->logger->info("LXC container stopped successfully!", InstanceLogMessage::SCOPE_PUBLIC, [
                        'instance' => $deviceInstance['uuid']]);
                else {
                    $this->logger->error("LXC container stopped with error!", InstanceLogMessage::SCOPE_PUBLIC, [
                        'instance' => $deviceInstance['uuid']]);
                }

                $result=$this->lxc_delete($deviceInstance["uuid"]);
                if ($result["state"]===InstanceStateMessage::STATE_ERROR) {
                    $this->logger->error("Error after lxc_delete in deleteLabInstance with device ".$deviceInstance["uuid"], InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $deviceInstance["uuid"]]);
                    $error=($error || true);
                }
            }*/
        }
        $this->logger->debug("All device deleted", InstanceLogMessage::SCOPE_PRIVATE);
        if (!$error) {
            $this->logger->debug("No error in deleteLabInstance");
            $result=array("state"=> InstanceStateMessage::STATE_DELETED, "uuid"=> $uuid, "options" => null);
        } else
            $this->logger->error("Error in deleteLabInstance",InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $uuid]);
        return $result;
    }

    /**
     * Start an instance described by JSON descriptor for a real device instance specified by UUID
     * 
     * @param string $descriptor JSON representation of a lab instance.
     * @param string $uuid UUID of the device instance to start.
     * @throws ProcessFailedException When a process failed to run.
     * @return array("state","uuid", "options") options is an array
     */
    public function startRealDeviceInstance(string $descriptor, string $uuid) {
        /** @var array $labInstance */
        $result=null;

        $labInstance = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);

        if (!is_array($labInstance)) {
            // invalid json
            $this->logger->error("Invalid JSON was provided!", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);

            throw new BadDescriptorException($labInstance);
        }
        
        $deviceInstance = array_filter($labInstance["deviceInstances"], function ($deviceInstance) use ($uuid) {
            return ($deviceInstance['uuid'] == $uuid && $deviceInstance['state'] != 'started');
        });

        if (!count($deviceInstance)) {
            $this->logger->info("Device instance is already started. Aborting.", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $uuid
            ]);
            // instance is already started or whatever : answer STATE_STARTED instead of
            // returning nothing (the front would then stay stuck in "starting")
            return [
                "state"   => InstanceStateMessage::STATE_STARTED,
                "uuid"    => $uuid,
                "options" => ["state" => "already_running"],
            ];
        } else {
            $deviceIndex = array_key_first($deviceInstance);
            $deviceInstance = $deviceInstance[$deviceIndex];
        }

        try {
            /*$this->logger->debug("Lab instance is starting", InstanceLogMessage::SCOPE_PRIVATE, [
            /*
            $this->logger->debug("Lab instance is starting", InstanceLogMessage::SCOPE_PRIVATE, [
                'labInstance' => $labInstance,
                'instance' => $deviceInstance['uuid']
            ]);
            */
            $labUser = $labInstance['owner']['uuid'];
            $ownedBy = $labInstance['ownedBy'];
            $labInstanceUuid = $labInstance['uuid'];
        } catch (ErrorException $e) {
            throw new BadDescriptorException($labInstance, "", 0, $e);
            $error=true;
        }
        //check if the device is connected to an outlet
        if (isset($deviceInstance["device"]["outlet"])) {
            $this->logger->debug("process output", InstanceLogMessage::SCOPE_PRIVATE, [
                "in function" => "yes"
            ]);
            $model = $deviceInstance["device"]["outlet"]["pdu"]["model"];
            $brand = $deviceInstance["device"]["outlet"]["pdu"]["brand"];
            $ip = $deviceInstance["device"]["outlet"]["pdu"]["ip"];
            $outlet = $deviceInstance["device"]["outlet"]["outlet"];
            $uuid = $deviceInstance['uuid'];

            $error = false;

            $response = $this->changePhysicalDeviceState($uuid, $deviceInstance, "start");
            if ($response["state"] === InstanceStateMessage::STATE_STARTED) {
                $this->logger->info("Device started successfully", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $deviceInstance['uuid'],
                ]);
                //get the port to connect to the device
                if ($port=$this->isLogin($deviceInstance)) {
                    $this->logger->info("Login access requested.", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid']

                    ]);
                    
                    $this->logger->debug("Starting ttyd process...", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $deviceInstance['uuid']
                        ]);

                    $command = "screen -S ".$uuid." -dm ttyd -W -p ".$port." -b /device/".$uuid." sshpass -f ".$this->kernel->getProjectDir()."/config/ssh/pass_server_ssh.txt ssh -t ".$this->server_ssh." 'telnet ".$deviceInstance["device"]["ip"]." ".$deviceInstance["device"]["port"]."'";                    
                    $process = Process::fromShellCommandline($command);
                    try {
                        $this->logger->debug("real device starting command: ".$command, InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $uuid
                            ]);
                        $process->start();
                        $process->waitUntil(function ($type,$output):bool {

                            $command="ps aux | grep ". $uuid . " | grep ttyd | grep -v grep | awk '{print $2}'";
                            $this->logger->debug("List ttyd:".$command, InstanceLogMessage::SCOPE_PRIVATE, [
                                'instance' => $uuid
                                ]);
                                
                            $process2 = Process::fromShellCommandline($command);
                            try { 
                                $process2->mustRun();
                                $pidInstance = $process2->getOutput();
                                $this->logger->debug("pid process list of ttyd started ", InstanceLogMessage::SCOPE_PRIVATE, [
                                    'instance' => $uuid,
                                    'pid' => $pidInstance,
                                    'error' => $error
                                    ]);
                            }   catch (ProcessFailedException $exception) {
                                $error=true;
                                $this->logger->error("Listing process to find ttyd process error !".$exception, InstanceLogMessage::SCOPE_PRIVATE, [
                                    'instance' => $uuid
                                    ]);
                            }
                            if ($pidInstance==""){
                                $error=true;
                                $this->logger->error("ttyd not started !", InstanceLogMessage::SCOPE_PRIVATE, [
                                    'instance' => $uuid
                                    ]);    
                            }
                            $this->logger->debug("State at end of tty_start process", InstanceLogMessage::SCOPE_PRIVATE, [
                                'instance' => $uuid,
                                'error' => $error
                                ]);
                        }
                        );
                    }
                    catch (ProcessFailedException $exception) {
                    $this->logger->error("process in error !".$exception, InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $uuid
                        ]);
                    }                

                    if ($error == false) {
                        $result=array(
                            "state" => InstanceStateMessage::STATE_STARTED,
                            "uuid" => $uuid,
                            "options" => null
                        );

                        $this->logger->info("ttyd process started for login", InstanceLogMessage::SCOPE_PUBLIC, [
                            'instance' => $deviceInstance['uuid']
                        ]);
                    }
                    else {
                        $error = true;
                        $result=array(
                            "state" => InstanceStateMessage::STATE_ERROR,
                            "uuid" => $uuid,
                            "options" => null
                        );
                        $this->logger->error("ttyd starting process in error for login!", InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $deviceInstance['uuid']
                         ]);
                    }
                }
                else {
                    $error = true;
                    $this->logger->debug("new port not found", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $deviceInstance['uuid'],
                    ]);
    
                    $result=array(
                        "state" => InstanceStateMessage::STATE_ERROR,
                        "uuid" => $uuid,
                        "options" => null
                    );
                }
                $response["error"]= $error;
                
                $this->logger->debug("State after ttyd for login", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid'],
                    'result-error' => $response["error"]
                ]);
            }
            else {
                $this->logger->debug("Could not start device instance", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid'],
                ]);

                $this->logger->error("Device has not been started", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $deviceInstance['uuid'],
                ]);
                $result=array(
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $uuid,
                    "options" => null
                );
            }

        }
        else {
            $this->logger->debug("The device is not connected to a pdu", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $deviceInstance['uuid'],
            ]);

            $result=array(
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $uuid,
                "options" => null
            );
        }
        return $result;
    }

    /**
     * Start an instance described by JSON descriptor for device instance specified by UUID.
     *
     * @param string $descriptor JSON representation of a lab instance.
     * @param string $uuid UUID of the device instance to start.
     * @param boolean if the DeviceInstance is called from a Sandbox
     * @throws ProcessFailedException When a process failed to run.
     * @return array("state","uuid", "options") options is an array
     */
    public function startDeviceInstance(string $descriptor, string $uuid,$sandbox=false) {

        $chaine_forward=null;
        $chaine_input=null;
        $chaine_output=null;
        

        /** @var array $labInstance */
        $result=null;
        //$this->logger->setUuid($uuid);
        $labInstance = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);
        
        //$this->logger->debug("[InstanceManager:startDeviceInstance]::Received JSON:".json_encode($labInstance, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)." []");

        if (!is_array($labInstance)) {
            // invalid json
            $this->logger->error("Invalid JSON was provided!", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);

            throw new BadDescriptorException($labInstance);
        }

        $labNetwork = new Network($labInstance['network']['ip']['addr'], $labInstance['network']['netmask']['addr']);
        $gateway = $labNetwork->getLastAddress();
        $bridgeName=$labInstance['bridgeName'];

        $this->Create_And_Secure_OVS($labInstance);
        
        $deviceInstance = array_filter($labInstance["deviceInstances"], function ($deviceInstance) use ($uuid) {
            return ($deviceInstance['uuid'] == $uuid && $deviceInstance['state'] != 'started');
        });

        if (!count($deviceInstance)) {
            $this->logger->info("Device instance is already started. Aborting.", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $uuid
            ]);
            // instance is already started or whatever : answer STATE_STARTED instead of
            // returning nothing (the front would then stay stuck in "starting")
            return [
                "state"   => InstanceStateMessage::STATE_STARTED,
                "uuid"    => $uuid,
                "options" => ["state" => "already_running"],
            ];
        } else {
            $deviceIndex = array_key_first($deviceInstance);
            $deviceInstance = $deviceInstance[$deviceIndex];
        }

        try {
            /*$this->logger->debug("Lab instance is starting", InstanceLogMessage::SCOPE_PRIVATE, [
                'labInstance' => $labInstance,
                'instance' => $deviceInstance['uuid']
            ]);*/
            $labUser = $labInstance['owner']['uuid'];
            $ownedBy = $labInstance['ownedBy'];
            $labInstanceUuid = $labInstance['uuid'];
            $image_src=$deviceInstance['device']['operatingSystem']['image'];
        } catch (ErrorException $e) {
            throw new BadDescriptorException($labInstance, "", 0, $e);
            $error=true;
        }

        $filesystem = new Filesystem();

        $instancePath = $this->kernel->getProjectDir() . "/instances";
        $instancePath .= ($ownedBy === 'group') ? '/group' : '/user';
        $instancePath .= '/' . $labUser;
        $instancePath .= '/' . $labInstanceUuid;
        $instancePath .= '/' . $uuid;

        $filesystem->mkdir($instancePath);
        if (!$filesystem->exists($this->kernel->getProjectDir() . "/images")) {
            $filesystem->mkdir($this->kernel->getProjectDir() . "/images");
        }

        if (strtolower($deviceInstance['device']['hypervisor']['name']) === 'qemu') {
            $result=$this->create_qemu_device($deviceInstance,$bridgeName,$instancePath,$sandbox);
                if ($result["state"] === InstanceStateMessage::STATE_STARTED) {
                    // $result["options"] is null on a successful fresh start (see create_qemu_device)
                    if (!isset($result["options"]["state"])) {
                        //Already started. Avoid to send message to front
                        $this->logger->info("This device can be configured on network:".$labNetwork. " with the gateway ".$gateway, InstanceLogMessage::SCOPE_PUBLIC, [
                            'instance' => $deviceInstance['uuid']
                        ]);
                    }         
            }
        }
        elseif ($deviceInstance['device']['hypervisor']['name'] === 'lxc' ){ //&& $deviceInstance['device']['name'] == 'Service') {
            $result=$this->create_lxc_device($deviceInstance,$bridgeName,$labNetwork,$gateway,$sandbox,$instancePath);
        }
        elseif (strtolower($deviceInstance['device']['hypervisor']['name']) === 'natif'){
            if (strtolower($deviceInstance['device']['type']) === "switch") {
                OVS::bringUpAllPorts($bridgeName,$this->logger);
                $result=array("state" => InstanceStateMessage::STATE_STARTED,
                        "uuid"=>$deviceInstance['uuid'],
                        "options" => null);
            }
        }
        

        if ($result["state"] === InstanceStateMessage::STATE_STARTED ) {
            if (!is_null($result["options"]) && !array_key_exists("state",$result["options"])) { //Already exist
                $this->logger->info("Device started successfully", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $deviceInstance['uuid']
                ]);
            } else {
                /*$this->logger->info("Device already started", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $deviceInstance['uuid']
                ]);*/
            }
        }
        else {
            $this->logger->error("Device not started successfully", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $deviceInstance['uuid']
            ]);
            throw new \Exception("Device not started successfully:" . $deviceInstance['uuid']);

            $result=array(
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $deviceInstance['uuid'],
                "options" => null
            );
        }

        $this->logger->debug("Return value after start device process", InstanceLogMessage::SCOPE_PRIVATE, [
            'return' => $result
        ]);

        return $result;

    }

    // Return an array 
    // "error" => boolean
    // "arg" => all arguments need to start the device
    // false otherwise
    private function remote_access_start($deviceInstance,$sandbox) {
        $result=[ "error" => false,
        "arg" => array()
        ];
        $error=false;
        if ($remote_port=$this->isLogin($deviceInstance)) {
            $this->logger->info("Login access requested.", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $deviceInstance['uuid']
            //'controlProtocolTypeInstances' => $deviceInstance['controlProtocolTypeInstances']
            ]);
            
            $this->logger->debug("[InstanceManager:remote_access_start]::Starting ttyd process...", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $deviceInstance['uuid']
                ]);
            $remote_interface=$this->getParameter('app.network.data.interface');
            $error=$this->ttyd_start($deviceInstance['uuid'],$remote_interface,$remote_port,$sandbox,"login");
            if ($error===false) {
                $this->logger->debug("[InstanceManager:remote_access_start]::ttyd process started for login", InstanceLogMessage::SCOPE_PUBLIC, [
                        'instance' => $deviceInstance['uuid']
                        ]);
            }
            else {
                $this->logger->error("ttyd starting process in error for login!", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid']
                    ]);
                $result["arg"]=array("state" => InstanceStateMessage::STATE_ERROR,
                        "uuid"=>$deviceInstance['uuid'],
                        "options" => null);
                $error=true;
            }
        }
        $result["error"]=$result["error"] || $error;
        
        $this->logger->debug("[InstanceManager:remote_access_start]::State after ttyd for login", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $deviceInstance['uuid'],
            'result-error' => $result["error"],
            'remote_port' => $remote_port
        ]);

        if ($remote_port=$this->isSerial($deviceInstance)) {
            $this->logger->info("Serial access requested. Adding server to Serial access.", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $deviceInstance['uuid']
            //'controlProtocolTypeInstances' => $deviceInstance['controlProtocolTypeInstances']
            ]);
            $new_free_port=$this->getFreePort();
            array_push($result["arg"],'-chardev','socket,id=serial0,server=on,telnet=on,port='.($new_free_port).',host=127.0.0.1,wait=off');
            array_push($result["arg"],'-serial','chardev:serial0');

            $this->logger->debug("[InstanceManager:remote_access_start]::Starting ttyd process for serial access...", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $deviceInstance['uuid']
                ]);
            $remote_interface=$this->getParameter('app.network.data.interface');
            $error=$this->ttyd_start($deviceInstance['uuid'],$remote_interface,$remote_port,$sandbox,"serial",$new_free_port);

            if ($error===false) {
                $this->logger->debug("[InstanceManager:remote_access_start]::ttyd process started for serial", InstanceLogMessage::SCOPE_PUBLIC, [
                        'instance' => $deviceInstance['uuid']
                        ]);
            }
            else {
                $this->logger->error("ttyd starting process in error for serial!", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid'],
                    'error' => $error
                    ]);
                    $result["arg"]=array("state" => InstanceStateMessage::STATE_ERROR,
                        "uuid"=>$deviceInstance['uuid'],
                        "options" => null);
                }
        }

        $result["error"]=$result["error"] || $error;

        $this->logger->debug("[InstanceManager:remote_access_start]::State after ttyd for serial", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $deviceInstance['uuid'],
            'result-error' => $result["error"]
        ]);

        if ($vncPort=$this->isVNC($deviceInstance)) {
            $this->logger->info("VNC access requested.", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $deviceInstance['uuid']
            //'deviceInstance' => $deviceInstance
            ]);
            $vncAddress = "0.0.0.0";

            $this->logger->debug("[InstanceManager:remote_access_start]::Starting websockify process...", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $deviceInstance['uuid']
                ]);
            
            $error=$this->websockify_start($deviceInstance['uuid'],$vncAddress,$vncPort);
            if ($error===true)
                $this->logger->debug("[InstanceManager:remote_access_start]::websockify doesn't start", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid'],
                    'result-error' => $error
                ]);
            else {
                $this->logger->debug("[InstanceManager:remote_access_start]::websockify started", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid'],
                    'result-error' => $error
                ]);
                array_push($result["arg"],'-vnc',$vncAddress.":".($vncPort - 5900));
            }
        }
        $result["error"]=$result["error"] || $error;

        $this->logger->debug("[InstanceManager:remote_access_start]::State after websockify", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $deviceInstance['uuid'],
            'result-error' => $result["error"]
        ]);

        return $result;
    }

 /**
 * @return true if error, false if no error occurs
 */
public function websockify_start($uuid, $IpAddress, $Port): bool
{
    $unitName = "websockify-$uuid";

    $status = $this->check_systemd_unit($unitName);
    if ($status === 'active') {
        $this->logger->info(
            "[InstanceManager:websockify_start]::Websockify already running, skipping start",
            InstanceLogMessage::SCOPE_PRIVATE,
            ['instance' => $uuid, 'unit' => $unitName]
        );
        return false; // pas d'erreur, déjà actif
    }

    // Si en état 'failed', on le stoppe d'abord pour pouvoir le relancer proprement
    if ($status === 'failed') {
        $this->websockify_stop($uuid);
    }

    $websockifyCommand = ['websockify'];

    if ($this->getParameter('app.services.proxy.wss')) {

        $this->logger->debug(
            "[InstanceManager:websockify_start]::Websocket use wss",
            InstanceLogMessage::SCOPE_PRIVATE,
            ['instance' => $uuid]
        );

        $websockifyCommand[] = '--cert='.$this->getParameter('app.services.proxy.cert');
        $websockifyCommand[] = '--key='.$this->getParameter('app.services.proxy.key');
    }

    $websockifyCommand[] = $IpAddress . ':' . ($Port + 1000);
    $websockifyCommand[] = $IpAddress . ':' . $Port;

    $command = array_merge([
        'systemd-run',
        '--unit='.$unitName,
        '--slice=remotelabz-worker-services.slice',
        '--property=Restart=on-failure',
        '--property=RestartSec=2',
        '--collect',
        '--'
    ], $websockifyCommand);

    $this->logger->debug(
        "[InstanceManager:websockify_start]::Starting websockify: ".implode(' ', $command),
        InstanceLogMessage::SCOPE_PRIVATE,
        ['instance' => $uuid]
    );

    try {

        $process = new Process($command);
        $process->setTimeout(10);
        $process->mustRun();

    } catch (\Exception $e) {

        $this->logger->error(
            "Failed to launch websockify: ".$e->getMessage(),
            InstanceLogMessage::SCOPE_PRIVATE,
            ['instance'=>$uuid]
        );

        return true;
    }

    // Vérification systemd
    try {

        $statusProcess = new Process([
            'systemctl',
            'is-active',
            $unitName
        ]);

        $statusProcess->mustRun();

        if (trim($statusProcess->getOutput()) !== 'active') {

            $this->logger->error(
                "Websockify service not active",
                InstanceLogMessage::SCOPE_PRIVATE,
                ['instance'=>$uuid]
            );

            return true;
        }

    } catch (\Exception $e) {

        $this->logger->error(
            "Unable to verify websockify status: ".$e->getMessage(),
            InstanceLogMessage::SCOPE_PRIVATE,
            ['instance'=>$uuid]
        );

        return true;
    }

    return false;
}

/**
 * Stop websockify service for a given instance uuid.
 */
public function websockify_stop(string $uuid): void
{
    $unitName = "websockify-$uuid";
    $status = $this->check_systemd_unit($unitName);

    $this->logger->debug(
        "[InstanceManager:websockify_stop]::Websockify status?",
        InstanceLogMessage::SCOPE_PRIVATE,
        ['instance' => $uuid, 'status' => $status]
    );

    if (in_array($status, ['active', 'activating', 'failed'])) {
        $process = new Process(['systemctl', 'stop', $unitName]);
        try {
            $process->mustRun();
            $this->logger->info(
                "[InstanceManager:websockify_stop]::Websockify stopped",
                InstanceLogMessage::SCOPE_PRIVATE,
                ['instance' => $uuid]
            );
        } catch (ProcessFailedException $exception) {
            $this->logger->error(
                "[InstanceManager:websockify_stop]::Failed to stop websockify: " . $exception->getMessage(),
                InstanceLogMessage::SCOPE_PRIVATE,
                ['instance' => $uuid]
            );
        }
    } else {
        $this->logger->debug(
            "[InstanceManager:websockify_stop]::Websockify not running, nothing to stop",
            InstanceLogMessage::SCOPE_PRIVATE,
            ['instance' => $uuid]
        );
    }
}


 /**
 * @return true if error, false otherwise
 * @param $sandbox : boolean true if from a sandbox
 * @param string $remote_protocol : serial or login
 */
public function ttyd_start($uuid,$interface,$port,$sandbox,$remote_protocol,$device_remote_port=null){
    $ttydCommand = ['ttyd'];
    $ttydCommand2 = null;
    $error=false;
    
    //$command = ['screen','-S',$uuid,'-dm','ttyd'];
        
    if ($sandbox)
        $this->logger->debug("[InstanceManager:ttyd_start]::ttyd called from sandbox", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $uuid
        ]);
    else
        $this->logger->debug("[InstanceManager:ttyd_start]::ttyd called from lab", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $uuid
        ]);

    if ($this->getParameter('app.services.proxy.wss')) {
        $this->logger->debug("[InstanceManager:ttyd_start]::ttyd use https", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $uuid
            ]);
        //array_push($command,'-S','-C',$this->getParameter('app.services.proxy.cert'),'-K',$this->getParameter('app.services.proxy.key'));
    } else
        $this->logger->debug("[InstanceManager:ttyd_start]::ttyd without https", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $uuid
            ]);

    if ($remote_protocol === "login") {
        if ($sandbox) {
            $this->logger->debug("[InstanceManager:ttyd_start]::Start device from Sandbox detected and login");
            #$commandTmux = "tmux -S /tmp/tmux-remotelabz new -d -s ".$uuid. " 'lxc-attach -n ".$uuid."'";  
            #$process = Process::fromShellCommandline($commandTmux);
            array_push($ttydCommand, '-W', '-p', (string)$port, '-b', '/device/' . $uuid, 
                'lxc-attach', '-n', $uuid);
        }
        else {
            $this->logger->debug("[InstanceManager:ttyd_start]::Start device from lab detected and login");
            #$commandTmux = "tmux -S /tmp/tmux-remotelabz new -d -s ".$uuid. " 'lxc-attach -n ".$uuid." -- login'";  
            #$commandTmux2 = "tmux -S /tmp/tmux-remotelabz new -d -s admin-".$uuid. " 'lxc-attach -n ".$uuid."'";  
            #$process = Process::fromShellCommandline($commandTmux);
            #$process2 = Process::fromShellCommandline($commandTmux2);
            //$command2 = ['screen','-S','admin-'.$uuid,'-dm','ttyd'];
            # login is not compatible with ttyd. We have to change it.
            //array_push($command, '-W','-p',$port,'-b','/device/'.$uuid,'lxc-attach','-n',$uuid,'--','/bin/login');
            array_push($ttydCommand, '-W', '-p', (string)$port, '-b', '/device/' . $uuid, 
                '/opt/remotelabz-worker/bin/ttyd-auth-wrapper.sh', $uuid);

            // Commande pour admin ttyd
            $ttydCommand2 = ['ttyd', '-W', '-p', (string)($port + 1), '-b', '/device/' . $uuid, 
                'lxc-attach', '-n', $uuid];
        }
    }
    elseif ($remote_protocol === "serial") {
            $this->logger->debug("[InstanceManager:ttyd_start]::Start serial detected");
            array_push($ttydCommand, '-W', '-p', (string)$port, '-b', '/device/' . $uuid, 
                'telnet', 'localhost', (string)$device_remote_port);
            #$commandTmux = "tmux -S /tmp/tmux-remotelabz new -d -s ".$uuid. " 'telnet localhost ".$device_remote_port."'";  
            #$process = Process::fromShellCommandline($commandTmux);
    }

    $unitName='ttyd-' . $uuid;
    $this->start_systemd_ttyd($uuid,$unitName,$ttydCommand);

    // Si ttyd admin est nécessaire
    if (isset($ttydCommand2)) {
        $unitName='ttyd-admin-' . $uuid;

        $this->start_systemd_ttyd($uuid,$unitName,$ttydCommand2);
    }

    return $error;
}

    /**
     * Create a qemu image file
     * @param string $img_base The base of the image
     * @param string $dst the file in which only the difference from $img_base will be saved
     * @return true if no error and false if an error occurs
     */
    public function qemu_create_relative_img($img_base,$dst,$uuid){
        $result=null;
        $process = new Process([ 'qemu-img', 'create', '-f', 'qcow2', '-F', 'qcow2', '-b', $img_base,$dst]);
        try {
            $process->mustRun();
            $result=true;
        }   catch (ProcessFailedException $exception) {
            $this->logger->error("[InstanceManager:qemu_create_relative_img]::QEMU commit error ! ".$exception->getMessage(), InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $uuid
                ]);
            $this->logger->error("[InstanceManager:qemu_create_relative_img]::QEMU commit error !", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $uuid
                    ]);
            $result=false;
        }
        return $result;
    }

    /**
     * Configure the dnsmasq configuration file to add the network in a range
     * @param string $uuid the $uuid of the device
     * @param string $first_ip the first IP of the range
     * @param string $last_ip the last IP of the range
     * @param string $netmask the netmaks of the network
     */
    public function lxc_add_dhcp_dnsmasq($image,$uuid,$first_ip,$last_ip,$netmask,$gateway){
        $line_to_add=$first_ip.",".$last_ip.",".$netmask.",1h";     
        $file_path="/var/lib/lxc/".$uuid."/rootfs/etc/dnsmasq.conf";
        $source_file_path="/var/lib/lxc/".$image."/rootfs/etc/dnsmasq.conf";
        $command="sed \
            -e \"s/RANGE_TO_DEFINED/".$line_to_add."/g\" \
            -e \"s/GW_TO_DEFINED/".$gateway."/g\" \
            ".$source_file_path." > ".$file_path;

        $process = Process::fromShellCommandline($command);
        $this->logger->debug("Add dhcp range to dnsmasq configuration:".$command, InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $uuid]);
            try {
                $process->mustRun();
            }   catch (ProcessFailedException $exception) {
                $this->logger->error("Dhcp adding in error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $uuid]);
            }
    }

    /**
     * Build a template file for LXC container with 1 network interface configured with the $network_addr IP
     * and the $gateway_IP as gateway
     * @param string $uuid the $uuid of the device
     * @param string $path the absolute path to the template to configured
     * @param string $bridgeName the bridge name on with we have to connect this container
     * @param string $network_addr the IP of the container
     * @param string $gateway_IP the gateway the container uses
     * @param boolean $from_sandbox true if this function is called from a sandbox
     * @param int $memory the memory in Byte for the container
     */
    public function build_template($uuid,$instance_path,$filename,string $bridgeName,string $network_addr,array $networkinterfaceinstance,string $gateway_IP,$from_sandbox,$memory,$cpu_number) {
        if (!is_null($networkinterfaceinstance) && count($networkinterfaceinstance)>0) {
            /*
            $this->logger->debug("[InstanceManager:build_template]::Build template networkinterfaceinstance.", InstanceLogMessage::SCOPE_PRIVATE, [
                "networkinterfaceinstance" => $networkinterfaceinstance[0]
            ]);    
            */
        }
        $path=$instance_path."/".$filename;

        $this->logger->debug("[InstanceManager:build_template]::Copying LXC template to instance path.", InstanceLogMessage::SCOPE_PRIVATE, [
                "instance_path" => $instance_path,
                "filename" => $filename
            ]);

        $command = [
                'cp',
                $this->kernel->getProjectDir().'/scripts/'.$filename,
                $path
        ];
            
            $this->logger->debug("[InstanceManager:build_template]::Copying LXC template to instance path.", InstanceLogMessage::SCOPE_PRIVATE, [
                "command" => implode(' ',$command)
            ]);
            
            $process = new Process($command);
            $process->setTimeout(600);
            try {
                $process->mustRun();
            }   catch (ProcessFailedException $exception) {
                $this->logger->error("Copying LXC template error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE);
            }

            //sed  -e "s/XVLANY/$VLAN/g" -e "s/NAME-CONT/$NAME/g" -e "s/IP-ADM/$ADMIN_IP\/$ADMIN_MASK/g" -e "s/IP-DATA/$DATA_IP\/$DATA_MASK/g" ${SOURCE} > $FILE
            $this->logger->debug("[InstanceManager:build_template]::Networkinterfaceinstance in template", InstanceLogMessage::SCOPE_PRIVATE, [
                "array" => $networkinterfaceinstance,
                "size" => count($networkinterfaceinstance)
            ]);
        
                $IP=$network_addr;
                $IP_GW=$gateway_IP;
                $MASK="24";
                $INTERFACE="eth0";
                $BRIDGE_NAME=$bridgeName;
                //random mac
            if (!is_null($networkinterfaceinstance) && count($networkinterfaceinstance)>0)
            {
                $MAC_ADDR=$networkinterfaceinstance[0]["macAddress"];
            } else
                $MAC_ADDR=$this->macgen();

            $memory=$memory*1024*1024;

            $cpuset=$this->SetCPU($cpu_number);
            $instancePath = "/var/lib/lxc/{$uuid}";

            $command="sed \
            -e \"s/NAME-CONT/".$uuid."/g\" \
            -e \"s/INTERFACE/".$INTERFACE."/g\" \
            -e \"s/BRIDGE_NAME/".$BRIDGE_NAME."/g\" \
            -e \"s/IP_GW/".$IP_GW."/g\" \
            -e \"s/IP/".$IP."\/".$MASK."/g\" \
            -e \"s/VLAN_UP/".str_replace("/","\/",$instance_path)."\/set_vlan/g\" \
            -e \"s/MEM-MAX/".$memory."/g\" \
            -e \"s/NUM-CPU/".$cpuset."/g\" \
            -e \"s/MAC_ADDR/".$MAC_ADDR."/g\" \
            -e \"s|DIR-ROOTFS|".$instancePath."/rootfs|g\" ".$path." > ".$path."-new";
            
            $process = Process::fromShellCommandline($command);
            $this->logger->debug("[InstanceManager:build_template]::Build template with sed:".$command, InstanceLogMessage::SCOPE_PRIVATE);
            try {
                $process->mustRun();
            }   catch (ProcessFailedException $exception) {
                $this->logger->error("sed exec to build template error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE);
            }


            $size=count($networkinterfaceinstance);
            if ($size>0) {
                $this->logger->debug("[InstanceManager:build_template]::More than one interface detected.", InstanceLogMessage::SCOPE_PRIVATE);
                $command="";
                $file=$path."-new";
                $i=0;
                if (!is_null($networkinterfaceinstance[$i]["networkInterface"]["vlan"])) {
                    $vlan=$networkinterfaceinstance[$i]["networkInterface"]["vlan"];
                    $this->logger->debug("Detect vlan ".$vlan, InstanceLogMessage::SCOPE_PRIVATE);
                }
             
                    if ($vlan>0) {
                        $command="echo \"lxc.net.".$i.".script.up = ".$instance_path."/set_vlan".$i."\" >> ".$file.";";
                        $process = Process::fromShellCommandline($command);
                        $this->logger->debug("Add line to script up:".$command, InstanceLogMessage::SCOPE_PRIVATE);
                        try {
                            $process->mustRun();
                        }   catch (ProcessFailedException $exception) {
                            $this->logger->error("Error when add line script_up ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE);
                        }
                        $command="";
                        $command=$command."echo \"#!/bin/sh\" > ".$instance_path."/set_vlan".$i.";";
                        $command=$command.'echo "/usr/bin/ovs-vsctl set port \${LXC_NET_PEER} vlan_mode=dot1q-tunnel tag='.$vlan.'" >> '.$instance_path.'/set_vlan'.$i.';';

                       // $command="sed -e \"s/VLAN/".$networkinterfaceinstance[$i]["networkInterface"]["vlan"]."/g\" ".$this->kernel->getProjectDir()."/scripts/set_vlan >> ".$instance_path."/set_vlan";

                        $this->logger->debug("Copying set_vlan".$i." script to instance path for vlan.".$networkinterfaceinstance[$i]["networkInterface"]["vlan"], InstanceLogMessage::SCOPE_PRIVATE, [
                            "command" => $command
                        ]);

                        $process = Process::fromShellCommandline($command);
                        $this->logger->debug("Set VLAN ".$networkinterfaceinstance[$i]["networkInterface"]["vlan"]." for the interface :".$command, InstanceLogMessage::SCOPE_PRIVATE);
                        try {
                            $process->mustRun();
                        }   catch (ProcessFailedException $exception) {
                            $this->logger->error("Set VLAN error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE);
                        }
                        chmod($instance_path."/set_vlan".$i,"755");
                    }

                for ($i=1; $i<$size; $i++){
                    $command=$command."echo \"lxc.net.".$i.".type = veth\" >> ".$file.";";
                    $command=$command."echo \"lxc.net.".$i.".name = eth".$i."\" >> ".$file.";";
                    $command=$command."echo \"lxc.net.".$i.".link = ".$BRIDGE_NAME."\" >> ".$file.";";
                    $command=$command."echo \"lxc.net.".$i.".flags = up\" >> ".$file.";";
                    $command=$command."echo \"lxc.net.".$i.".hwaddr = ".$networkinterfaceinstance[$i]["macAddress"]."\" >> ".$file.";";
                    $process = Process::fromShellCommandline($command);
                    $this->logger->debug("Add interface in template file: ".$command, InstanceLogMessage::SCOPE_PRIVATE);
                    try {
                        $process->mustRun();
                    }   catch (ProcessFailedException $exception) {
                        $this->logger->error("Error to add interface in template file ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE);
                    }
                    $command="";
                    $vlan=$networkinterfaceinstance[$i]["networkInterface"]["vlan"];
                    if ($vlan>0) {
                        $command="echo \"lxc.net.".$i.".script.up = ".$instance_path."/set_vlan".$i."\" >> ".$file.";";
                        $process = Process::fromShellCommandline($command);
                        $this->logger->debug("Add line to script up:".$command, InstanceLogMessage::SCOPE_PRIVATE);
                        try {
                            $process->mustRun();
                        }   catch (ProcessFailedException $exception) {
                            $this->logger->error("Error when add line script_up ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE);
                        }
                        $command="";
                        $command=$command."echo \"#!/bin/sh\" > ".$instance_path."/set_vlan".$i.";";
                        $command=$command.'echo "/usr/bin/ovs-vsctl set port \${LXC_NET_PEER} vlan_mode=dot1q-tunnel tag='.$vlan.'" >> '.$instance_path.'/set_vlan'.$i.';';

                       // $command="sed -e \"s/VLAN/".$networkinterfaceinstance[$i]["networkInterface"]["vlan"]."/g\" ".$this->kernel->getProjectDir()."/scripts/set_vlan >> ".$instance_path."/set_vlan";

                        $this->logger->debug("Copying set_vlan".$i." script to instance path for vlan.".$networkinterfaceinstance[$i]["networkInterface"]["vlan"], InstanceLogMessage::SCOPE_PRIVATE, [
                            "command" => $command
                        ]);

                        $process = Process::fromShellCommandline($command);
                        $this->logger->debug("Set VLAN ".$networkinterfaceinstance[$i]["networkInterface"]["vlan"]." for the interface :".$command, InstanceLogMessage::SCOPE_PRIVATE);
                        try {
                            $process->mustRun();
                        }   catch (ProcessFailedException $exception) {
                            $this->logger->error("Set VLAN error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE);
                        }
                        chmod($instance_path."/set_vlan".$i,"755");
                }
            
            
            }
                $process = Process::fromShellCommandline($command);
                $this->logger->debug("Add more network interfaces to the template :".$command, InstanceLogMessage::SCOPE_PRIVATE);
                try {
                    $process->mustRun();
                }   catch (ProcessFailedException $exception) {
                    $this->logger->error("echo exec to add more network interfaces to the template error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE);
                }
            }

    }

    private function SetCPU(int $cpu_number): string {
        $cores = $this->getAvailableHostCores();

        if ($cpu_number < 1 || $cpu_number > count($cores)) {
            throw new InvalidArgumentException(
                "cpu_number must be between 1 and " . count($cores)
            );
        }

        shuffle($cores);
        $selected = array_slice($cores, 0, $cpu_number);
        sort($selected);
        return implode(',', $selected);
    }

    private function getAvailableHostCores(): array {
        $count = (int) @shell_exec('nproc');
        if ($count > 0) {
            return range(0, $count - 1);
        }

        $online = @file_get_contents('/sys/devices/system/cpu/online');
        if ($online === false) {
            return [];
        }

        $cores = [];
        foreach (explode(',', trim($online)) as $range) {
            if (strpos($range, '-') !== false) {
                [$start, $end] = explode('-', $range);
                $cores = array_merge($cores, range((int)$start, (int)$end));
            } else {
                $cores[] = (int)$range;
            }
        }
        return $cores;
    }

    /**
     * Test if the LXC container with name $name exists
     * @param string $name : the name of the LXC container to test
     */
    public function lxc_exist(string $name) {
        
        //$process = new Process(['lxc-ls','-f','|grep','-e',"$name",'|grep','-v','grep']);      
        //$process = new Process('lxc-ls -f | grep "$VAR1" | grep -v "$VAR2"');
        //$cmd="lxc-ls -f | grep ".$name;
        $process = Process::fromShellCommandline("lxc-ls -f");

        try {
            $process->mustRun();
        } catch (ProcessFailedException $exception) {
            $this->logger->error("Execution lxc list error", InstanceLogMessage::SCOPE_PRIVATE, $exception->getMessage());
        }
        //Filter each ligne because the fromShellCommandLine("lxc-ls -f |grep $name | grep -v grep") doesn't work.
        //May be because the | and a - in the $name generate an issue
        //The pipe seems not to work in an array
        $exist=false;
        foreach( explode(' ',preg_replace('/\s+/',' ',$process->getOutput())) as $chr) {
            //$this->logger->debug("line:".$chr, InstanceLogMessage::SCOPE_PRIVATE);    
            if (strcmp($chr,$name) == 0){
                $exist=true || $exist;
            }
            else {
                $exist=false || $exist;
            }
        }

        //$this->logger->debug("LXC container $name existence testing. Process return:".$exist, InstanceLogMessage::SCOPE_PRIVATE);
        
        if ($exist) {
            $this->logger->debug("[InstanceManager:lxc_exist]::The LXC container $name exists", InstanceLogMessage::SCOPE_PRIVATE);
        }
        else {
            $this->logger->debug("[InstanceManager:lxc_exist]::The LXC container $name doesn't exist", InstanceLogMessage::SCOPE_PRIVATE);
        }

        return $exist;
    }

    /**
     * Fuction to create a network for LXD
     * @param string $uuid the $uuid of the device
     * @param string $bridgeName the bridge name on with we have to connect this container
     * @param string $network_addr the IP of the container
     * @param string $gateway_IP the gateway the container uses
     */

     public function create_lxd_network($uuid,string $bridgeName,string $network_addr,string $gateway_IP,string $mask) {
        $ipv4_address='ipv4.address='.$network_addr.'/'.$mask;
        $command = [
            'lxc','network','create','uuid-network','--type=bridge',$ipv4_address,'ipv6.address=none'
        ];
     }
    /**
     * Function to start qemu
     * TODO finish this function qemu_start
     * @param array $parameters Array of all parameters to the command qemu.
     * @param string $uuid UUID of the device instance to start.
     * @param bool $cpuHost Utiliser '-cpu qemu64' (KVM) au lieu de '-cpu max'.
     * @return 0 : stop to start, no error
     * @return 2 : error
     * @return 1 : already started
     */
    public function qemu_start(array $parameters,string $uuid,bool $cpuHost = false){
        $arch = posix_uname()['machine'];
        $error=0;
        $scopeName = 'qemu-' . $uuid . '.scope';

        // ---------------------------------------------------------------
        // Vérifier si le scope systemd de cette VM est déjà actif.
        // Cela arrive typiquement lors d'un redémarrage du worker :
        // la VM tourne toujours dans son scope isolé même si le service
        // remotelabz-worker a redémarré.
        // ---------------------------------------------------------------
        $checkProcess = new Process(['systemctl', 'is-active', $scopeName]);
        $checkProcess->run(); // run() et non mustRun() : is-active retourne 3 si inactif
        $status = trim($checkProcess->getOutput());

        $this->logger->debug("[InstanceManager:qemu_start]::QEMU scope pre-check", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $uuid,
            'scope'    => $scopeName,
            'status'   => $status
        ]);

        if ($status === 'active') {
            $this->logger->debug(
                "[InstanceManager:qemu_start]::QEMU scope already active, VM is already running. Skipping start.",
                InstanceLogMessage::SCOPE_PUBLIC,
                ['instance' => $uuid, 'scope' => $scopeName]
            );
            return 1;
        }

        $command = [
            'qemu-system-' . $arch,
            '-machine', 'accel=kvm:tcg',
            '-cpu', $cpuHost ? 'qemu64' : 'max',
            '-display', 'none',
            '-daemonize',
            '-name', "$uuid",
            '-nodefaults'
        ];     

        foreach ($parameters as $parametersType) {
            foreach ($parametersType as $parameter) {
                if (!is_null($parameter) && $parameter != "") {
                /*    if (gettype($parameter)==="string")
                        $this->logger->debug('parameters string:'.$parameter);
                    if (gettype($parameter)==="array")
                        $this->logger->debug('parameters array:',$parameter);*/
                    array_push($command, $parameter);
                }
            }
        }

        // Wrapper avec systemd-run pour isoler complètement du service
        $systemdCommand = [
            'systemd-run',
            '--scope',                    // Crée un scope au lieu d'un service
            '--unit=qemu-' . $uuid,      // Nom unique pour l'unité
            '--description=QEMU_VM_' . $uuid,
            '--slice=remotelabz-worker-vms.slice', // Grouper dans un slice dédié
            '--'
        ];
    
        $fullCommand = array_merge($systemdCommand, $command);

        $this->logger->debug("[InstanceManager:qemu_start]::Starting QEMU virtual machine.", InstanceLogMessage::SCOPE_PRIVATE, [
            "command" => implode(' ',preg_replace('/\s+/', ' ', $command))
        ]);

        $process = new Process($fullCommand);
        try {
            $process->mustRun();
        }   catch (ProcessFailedException $exception) {

            $message=explode("in /",explode("Error Output:",$exception)[1])[0];
            $this->logger->debug("Detect write lock", InstanceLogMessage::SCOPE_PRIVATE,[ 'message' => $message]);
            if (str_contains($message,"lock\nIs another process using the image")) {
                //$this->logger->debug("Detect write lock", InstanceLogMessage::SCOPE_PRIVATE,[ 'instance' => $uuid]);
                $this->logger->debug("[InstanceManager:qemu_start]::QEMU virtual machine already started", InstanceLogMessage::SCOPE_PRIVATE,[ 'instance' => $uuid]);
                $error=2;
            } else {
                $this->logger->error("Starting QEMU virtual machine error! ".$message, InstanceLogMessage::SCOPE_PUBLIC,
                [ 'instance' => $uuid]);
                //$this->logger->debug("Starting QEMU virtual machine error! ".$exception, InstanceLogMessage::SCOPE_PRIVATE);
                $error=2;
            }
        }
        $this->logger->debug("[InstanceManager:qemu_start]::Value of error at the end of the qemu_start ".$error, InstanceLogMessage::SCOPE_PUBLIC,
                [ 'instance' => $uuid,
                  'error'=> $error]);

        return $error;
    }

    /**
     * Function to clone a LXC container
     * @param string $src_lxc_name Name of the LXC contianer to clone.
     * @param string $dst_lxc_name Name of the new LXC container created.
     */
    /*
    public function lxd_clone(string $src_lxc_name,string $dst_lxc_name){
        $command = [
            'lxc copy',
            "$src_lxc_name",
            "$dst_lxc_name"
        ];
        $this->logger->info("Cloning LXD container in progress", InstanceLogMessage::SCOPE_PUBLIC, [
            'instance' => $dst_lxc_name]
        );
        $this->logger->debug("Cloning LXD container.", InstanceLogMessage::SCOPE_PRIVATE, [
            "command" => implode(' ',$command),
            'instance' => $dst_lxc_name
        ]);

        $process = new Process($command);
        try {
            $process->mustRun();
        }   catch (ProcessFailedException $exception) {
            $this->logger->error("LXD container cloned error ! ", InstanceLogMessage::SCOPE_PRIVATE, [
                'error' => $exception->getMessage(),
                'instance' => $dst_lxc_name
            ]);
        }

        $this->logger->info("LXD container cloned successfully", InstanceLogMessage::SCOPE_PUBLIC, [
            'instance' => $dst_lxc_name]);
    }
    */
    
    /**
     * Function to clone a LXC container
     * @param string $src_lxc_name Name of the LXC contianer to clone.
     * @param string $dst_lxc_name Name of the new LXC container created.
     * @return $error: true if error or false if no error
     */
    /**
     * @var resource[] Open file handles holding lxc_clone slots (flock)
     */
    private array $lxcCloneSlotHandles = [];

    public function lxc_clone(string $src_lxc_name,string $dst_lxc_name){
        $error=null;
        $srcRootfsPath = "/var/lib/lxc/{$src_lxc_name}/rootfs";
        $dstRootfsPath = "/var/lib/lxc/{$dst_lxc_name}/rootfs";

        $this->logger->info("Cloning LXC container in progress", InstanceLogMessage::SCOPE_PUBLIC, [
            'instance' => $dst_lxc_name]
        );
        $this->logger->debug("Cloning LXC container from {$srcRootfsPath} to {$dstRootfsPath}", InstanceLogMessage::SCOPE_PRIVATE, []);

        $this->acquireLxcCloneSlot($dst_lxc_name);
        try {
            $filesystem = new Filesystem();
            if (!$filesystem->exists($srcRootfsPath)) {
                $this->logger->error("Source LXC rootfs does not exist", InstanceLogMessage::SCOPE_PUBLIC, [
                    'error' => "Source rootfs path: {$srcRootfsPath}",
                    'instance' => $dst_lxc_name
                ]);
                return true;
            }

            if (!$filesystem->exists($dstRootfsPath)) {
                $filesystem->mkdir($dstRootfsPath);
            }

            $command = sprintf(
                'cp "%s" "%s" && sed -i "s|^lxc.rootfs.path = .*$|lxc.rootfs.path = %s|g" "%s"',
                "{$srcRootfsPath}/../config",
                "{$dstRootfsPath}/../config",
                $dstRootfsPath,
                "{$dstRootfsPath}/../config"
            );

            $process = Process::fromShellCommandline($command);
            try {
                $process->mustRun();
                $this->logger->debug("[InstanceManager:lxc_clone]::LXC template config copied", InstanceLogMessage::SCOPE_PRIVATE, [
                    "source" => "{$srcRootfsPath}/../config",
                    "destination" => "{$dstRootfsPath}/../config"
                ]);
            } catch (ProcessFailedException $exception) {
                $this->logger->error("Copying LXC config failed: " . $exception->getMessage(), InstanceLogMessage::SCOPE_PRIVATE, [
                    "instance" => $dst_lxc_name
                ]);
            }

            $command = sprintf(
                'sudo rsync -aAXv --delete "%s/" "%s/" 2>&1',
                $srcRootfsPath,
                $dstRootfsPath
            );

            $process = Process::fromShellCommandline($command);
            $process->setTimeout(600);
            try {
                $process->run();
                if (!$process->isSuccessful()) {
                    throw new ProcessFailedException($process);
                }
                $error=false;
            }   catch (ProcessFailedException $exception) {
                $error=true;
                $this->logger->error("LXC container cloned is in error ! ", InstanceLogMessage::SCOPE_PUBLIC, [
                    'error' => $exception->getMessage(),
                    'instance' => $dst_lxc_name
                ]);
            }
            if (!$error)
                $this->logger->info("LXC container cloned successfully", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $dst_lxc_name]);
        } finally {
            $this->releaseLxcCloneSlots();
        }

        return $error;
    }

    /**
     * Acquire a slot in the lxc_clone concurrency pool.
     * The pool is implemented as N lock files protected by flock(), so the
     * limit is enforced across all worker processes (all messenger consumers).
     * flock() locks are released automatically by the kernel when a process
     * dies, so no stale lock can ever be left behind.
     *
     * @param string $instance Instance name, for logging purposes only
     */
    private function acquireLxcCloneSlot(string $instance): void
    {
        $maxConcurrent = (int) $this->params->get('app.lxc.clone.max_concurrent');
        if ($maxConcurrent <= 0) {
            return;
        }

        $lockDir = $this->install_directory . '/var/run/lxc-clone';
        (new Filesystem())->mkdir($lockDir);

        $this->logger->debug(
            "[InstanceManager:lxc_clone]::Waiting for a free clone slot (max concurrent rsync: {$maxConcurrent})",
            InstanceLogMessage::SCOPE_PRIVATE,
            ['instance' => $instance]
        );

        while (true) {
            for ($i = 0; $i < $maxConcurrent; $i++) {
                $handle = fopen("{$lockDir}/slot-{$i}.lock", 'c');
                if ($handle !== false && flock($handle, LOCK_EX | LOCK_NB)) {
                    $this->lxcCloneSlotHandles[] = $handle;
                    return;
                }
                if ($handle !== false) {
                    fclose($handle);
                }
            }
            usleep(200000);
        }
    }

    /**
     * Release all slots held by this process.
     */
    private function releaseLxcCloneSlots(): void
    {
        foreach ($this->lxcCloneSlotHandles as $handle) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        $this->lxcCloneSlotHandles = [];
    }

    /**
     * Function to create a LXC container
     * @param string $lxc_name Name of the LXC contianer to create.
     * @param string $lxc_dist Distribution of the LXC contianer to create.
     * @param string $lxc_release release/version of the LXC contianer to create.
     * @return $error: true if error or false if no error
     */
    public function lxc_create(string $lxc_name, string $lxc_dist, string $lxc_release){
        $error=null;
        $command = [
            'lxc-create',
            '-t',
            'download',
            '-n',
            "$lxc_name",
            "--",
            "-d",
            "$lxc_dist",
            "-r",
            "$lxc_release",
            "-a",
            "amd64"
        ];
        $this->logger->info("Creating LXC container in progress", InstanceLogMessage::SCOPE_PUBLIC, [
            'instance' => $lxc_name]
        );
        $this->logger->debug("[InstanceManager:lxc_create]::Creating LXC container.", InstanceLogMessage::SCOPE_PRIVATE, [
            "command" => implode(' ',$command)
        ]);

        $process = new Process($command);
        $process->setTimeout(600);
        try {
            $process->mustRun();
            $error=false;
        }   catch (ProcessFailedException $exception) {
            $error=true;
            $this->logger->error("LXC container created is in error ! ", InstanceLogMessage::SCOPE_PUBLIC, [
                'error' => $exception->getMessage(),
                'instance' => $lxc_name
            ]);
        }
        if (!$error)
            $this->logger->info("LXC container created successfully", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $lxc_name]);

        return $error;
        
    }

    /**
     * Delete a lxc container
     * @param string $uuid UUID of LXC contianer to delete.
     */
    public function lxc_delete(string $uuid){
        $result=null;
        
        // Guard 1: skip cleanly if the container is already gone (avoids a
        // needless "container not found" error, e.g. on retry/race conditions)
        if (!$this->lxc_exist($uuid)) {
            $this->logger->info("LXC container already absent, nothing to delete.", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $uuid
            ]);
            return array(
                "state" => InstanceStateMessage::STATE_DELETED,
                "uuid" => $uuid,
                "options" => null
            );
        }

        // Guard 2: rootfs path sanity check, useful for logging/diagnosis
        $rootfsPath = "/var/lib/lxc/{$uuid}/rootfs";
        if (!file_exists($rootfsPath)) {
            $this->logger->warning("LXC container is registered but rootfs is missing.", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $uuid,
                'rootfs' => $rootfsPath
            ]);
        }

        // Guard 3: the rootfs is normally a mounted LVM logical volume
        // (see lxc_setup_disk). It MUST be unmounted (and the LV removed)
        // BEFORE we try to delete the container directory tree, otherwise
        // lxc-destroy / rm -rf will fail with "Device or resource busy" /
        // "Inappropriate ioctl for device" on the mount point itself.
        $this->lxc_remove_disk($uuid);

        $command = [
            'lxc-destroy',
            '-n',
            "$uuid"
        ];

        $this->logger->debug("[InstanceManager:lxc_delete]::Deleting LXC container.", InstanceLogMessage::SCOPE_PRIVATE, [
            "command" => implode(' ',$command)
        ]);

        $process = new Process($command);
        $process->setTimeout(600);
        try {
            $process->mustRun();
            $result=array(
                "state" => InstanceStateMessage::STATE_DELETED,
                "uuid" => $uuid,
                "options" => null
                );
            $error=false;
        }   catch (ProcessFailedException $exception) {
            $this->logger->debug("ERROR: LXC container deleted error ! ".$exception->getMessage(), InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $uuid]);

            // lxc-destroy's internal recursive rmdir can fail on device nodes/xattrs
            // (ENOTTY: Inappropriate ioctl for device). Fall back to a plain rm -rf,
            // which doesn't go through the same code path.
            $fallback = Process::fromShellCommandline("sudo rm -rf /var/lib/lxc/{$uuid}");
            $fallback->setTimeout(600);
            try {
                $fallback->mustRun();
                $this->logger->info("LXC container removed via fallback rm -rf after lxc-destroy failure.", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $uuid]);
                $result = array("state" => InstanceStateMessage::STATE_DELETED, "uuid" => $uuid, "options" => null);
                $error = false;
            } catch (ProcessFailedException $fallbackException) {
                $this->logger->debug("ERROR: Fallback rm -rf also failed ! ".$fallbackException->getMessage(), InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $uuid]);
                $result = array("state" => InstanceStateMessage::STATE_ERROR, "uuid" => $uuid, "options" => null);
                $error = true;
            }
        }
        if (!$error) {
            $this->logger->info("LXC container deleted successfully!", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $uuid]);
            
            $archivePath = "/var/lib/lxc/{$uuid}.tgz";
            if (file_exists($archivePath)) {
                unlink($archivePath);
                $this->logger->debug("Deleted archive file: {$archivePath}", InstanceLogMessage::SCOPE_PRIVATE);
            }
        }

        return $result;
    }


private function lxc_is_running(string $lxc_name): bool
{
    $checkCommand = ['lxc-info', '-n', $lxc_name, '-s'];
    $checkProcess = new Process($checkCommand);
    $checkProcess->run();

    if (strpos($checkProcess->getOutput(), 'RUNNING')) {
        $this->logger->debug("[InstanceManager:lxc_is_running]::LXC ".$lxc_name." is running.", InstanceLogMessage::SCOPE_PRIVATE, [
                "instance" => $lxc_name
            ]);
        return true;
    }
    else {
        $this->logger->debug("[InstanceManager:lxc_is_running]::LXC ".$lxc_name." is not running.", InstanceLogMessage::SCOPE_PRIVATE, [
                "instance" => $lxc_name
            ]);
        return false;
    }
}

    /**
     * Function to start lxc
     * @param array $parameters Array of all parameters to the command qemu.
     * @param string $uuid UUID of the device instance to start.
     * @param string $template the absolute path to the template file of the LXC container
     * @return array $result is an array("state","uuid")
     */
    public function lxc_start(string $lxc_name, string $template): ?array
    {
        if ( $this->lxc_is_running($lxc_name) === true ) {
            $this->logger->info("LXC container is already running.", 
                InstanceLogMessage::SCOPE_PRIVATE, [
                    "lxc_name" => $lxc_name,
                    "instance" => $lxc_name
                ]);
            
            return [
                "state" => InstanceStateMessage::STATE_STARTED,
                "uuid" => $lxc_name,
                "options" => [ "state" => "already_running"
                ]
            ];
        } else {

            $result = null;
            // Wrapper avec systemd-run pour isoler complètement
            $command = [
                'systemd-run',
                '--unit=lxc-' . $lxc_name,
                '--slice=remotelabz-worker-containers.slice',
                '--property=Restart=no',
                '--property=KillMode=process',
                '--property=Delegate=yes',
                '--collect',
                '--description=LXC_Container_' . $lxc_name,
                '--'
            ];
            
            $fullCommand = array_merge($command, [
                'lxc-start',
                '-n', $lxc_name,
                '-f', $template,
                "--foreground"
            ]);
            $this->logger->debug("[InstanceManager:lxc_start]::Starting LXC container.", InstanceLogMessage::SCOPE_PRIVATE, [
                "command" => implode(' ', $fullCommand),
                "instance" => $lxc_name
            ]);

            $process = new Process($fullCommand);
            $process->setTimeout(600);

            try {
                $process->mustRun();
                
                $this->logger->info("LXC container started successfully.", 
                    InstanceLogMessage::SCOPE_PRIVATE, [
                        "lxc_name" => $lxc_name,
                        "instance" => $lxc_name
                    ]);

                $result = [
                    "state" => InstanceStateMessage::STATE_STARTED,
                    "uuid" => $lxc_name,
                    "options" => null
                ];

            } catch (ProcessFailedException $exception) {
                $this->logger->error("LXC container start error !", InstanceLogMessage::SCOPE_PRIVATE, [
                    "instance" => $lxc_name,
                    "error" => $exception->getMessage()
                ]);
                $result = [
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $lxc_name,
                    "options" => null
                ];
            }
        }

        return $result;
    }

    /**
     * Stop a device instance described by JSON descriptor for device instance specified by UUID.
     *
     * @param string $descriptor JSON representation of a device instance.
     * @param string $uuid UUID of the device instance to stop.
     * @throws ProcessFailedException When a process failed to run.
     * @return void
     */

    public function stopDeviceInstance(string $descriptor, string $uuid) {
        $result=null;
        $this->logger->setUuid($uuid);

        $labInstance = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);

        if (!is_array($labInstance)) {
            // invalid json
            $this->logger->error("Invalid JSON was provided!", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);
            throw new BadDescriptorException($labInstance);
        }
        /*
        $this->logger->debug("Device instance stopping", InstanceLogMessage::SCOPE_PRIVATE, [
                                    'labInstance' => $labInstance
                            ]);
        */

        // Network interfaces
        $deviceInstance = array_filter($labInstance["deviceInstances"], function ($deviceInstance) use ($uuid) {
            return ($deviceInstance['uuid'] === $uuid && $deviceInstance['state'] != 'stopped');
        });

        if (!count($deviceInstance)) {
            $this->logger->debug("[InstanceManager:stopDeviceInstance]::Device instance is already stopped.", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $deviceInstance['uuid']]);
            // instance is already stopped or whatever
        } else {
            $deviceIndex = array_key_first($deviceInstance);
            $deviceInstance = $deviceInstance[$deviceIndex];
            $this->logger->debug("Device instance stopping", InstanceLogMessage::SCOPE_PRIVATE, [
                                    'deviceInstance' => $deviceInstance
                            ]);
        }

        if (strtolower($deviceInstance['device']['hypervisor']['name'] === 'qemu')) {
            $result=$this->stop_device_qemu($uuid,$deviceInstance,$labInstance);
        } elseif (strtolower($deviceInstance['device']['hypervisor']['name'] === 'lxc')) {
            $result=$this->stop_device_lxc($uuid,$deviceInstance,$labInstance);
        }
        elseif (strtolower($deviceInstance['device']['hypervisor']['name'] === 'physical')) {
            $result=$this->stop_device_physical($uuid,$deviceInstance,$labInstance);
        }
        elseif (strtolower($deviceInstance['device']['hypervisor']['name']) === 'natif'){

            $this->logger->debug("[InstanceManager:stopDeviceInstance]::Device instance stopped.", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $deviceInstance['uuid'],
                'name' => strtolower($deviceInstance['device']['name'])
            
            ]);
            if (strtolower($deviceInstance['device']['name']) === "switch") {
                
                $bridgeName=$labInstance['bridgeName'];
                OVS::shutdownAllPorts($bridgeName,$this->logger);
                $result=array(
                        "state" => InstanceStateMessage::STATE_STOPPED,
                        "uuid"=>$deviceInstance['uuid'],
                        "options" => null
                    );
            }
            else {
                // Si ce n'est pas un switch mais un autre dispositif natif
                $result=array("state" => InstanceStateMessage::STATE_STOPPED,
                        "uuid"=>$deviceInstance['uuid'],
                        "options" => null);
            }
        }

        return $result;
    }
    

    /**
    * @return true if no error, false if error
    */
    public function qemu_stop($uuid) {
        $result = true;
        $scopeName = 'qemu-' . $uuid . '.scope';

        // Vérifier si le scope systemd existe et est actif
        $checkProcess = new Process(['systemctl', 'is-active', $scopeName]);
        $checkProcess->run();
        $status = trim($checkProcess->getOutput());

        $this->logger->debug("[InstanceManager:qemu_stop]::QEMU scope status", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $uuid,
            'scope'    => $scopeName,
            'status'   => $status
        ]);

        if (in_array($status, ['active', 'activating', 'deactivating', 'failed'])) {
            // Arrêt propre via systemd (SIGTERM puis SIGKILL si nécessaire)
            $stopProcess = new Process(['systemctl', 'stop', $scopeName]);
            try {
                $stopProcess->setTimeout(30);
                $stopProcess->mustRun();
                $this->logger->info("QEMU scope stopped successfully", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $uuid,
                    'scope'    => $scopeName
                ]);
            } catch (ProcessFailedException $exception) {
                $this->logger->error("[InstanceManager:qemu_stop]::Failed to stop QEMU scope: " . $exception->getMessage(), InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $uuid,
                    'scope'    => $scopeName
                ]);
                $result = false;
            }
        } else {
            // Le scope n'existe pas ou est déjà inactif
            // Fallback : chercher un éventuel processus qemu orphelin
            $this->logger->debug("[InstanceManager:qemu_stop]::Scope not active, checking for orphan QEMU process", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $uuid
            ]);

            $psProcess = Process::fromShellCommandline("ps aux | grep -e " . $uuid . " | grep -e qemu | grep -v grep | awk '{print $2}'");
            try {
                $psProcess->mustRun();
            } catch (ProcessFailedException $exception) {
                $this->logger->error("[InstanceManager:qemu_stop]::Process listing error: " . $exception->getMessage(), InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $uuid
                ]);
                return false;
            }

            $pidInstance = trim($psProcess->getOutput());
            if ($pidInstance !== "") {
                foreach (explode("\n", $pidInstance) as $pid) {
                    $pid = trim($pid);
                    if ($pid !== "") {
                        $killProcess = new Process(['kill', '-15', $pid]); // SIGTERM d'abord
                        try {
                            $killProcess->mustRun();
                        } catch (ProcessFailedException $exception) {
                            $this->logger->error("[InstanceManager:qemu_stop]::Kill error: " . $exception->getMessage(), InstanceLogMessage::SCOPE_PRIVATE, [
                                'instance' => $uuid,
                                'pid'      => $pid
                            ]);
                            $result = false;
                        }
                    }
                }
            } else {
                $this->logger->debug("[InstanceManager:qemu_stop]::No QEMU process found for instance", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $uuid
                ]);
            }
        }

        return $result;
    }


    /**
     * Function to start lxc
     * TODO finish this function lxc_stop
     * @param array $parameters Array of all parameters to the command qemu.
     * @param string $uuid UUID of the device instance to start.
     * @return array $result is an array("state","uuid")
     */
    public function lxc_stop(string $lxc_name){
        $result=null;
        $this->stop_systemd_ttyd($lxc_name,'ttyd-'.$lxc_name);
        $this->stop_systemd_ttyd($lxc_name,'ttyd-admin-'.$lxc_name);

        $command = [
            'lxc-info',
            '-n',
            "$lxc_name",
            "-s"
        ];

        
        $process = new Process($command);
        try {
            $process->mustRun();
            if (str_contains($process->getOutput(),"STOPPED")) {
                $this->logger->debug("[InstanceManager:lxc_stop]::LXC container already stopped.", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $lxc_name]);
                $result=array(
                    "state" => InstanceStateMessage::STATE_STOPPED,
                    "uuid" => $lxc_name,
                    "options" => null
                );
            }
            else {
                $this->logger->debug("[InstanceManager:lxc_stop]::LXC container is running.", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $lxc_name]);
                $command = [
                    'lxc-stop',
                    '-n',
                    "$lxc_name"
                ];

                $this->logger->debug("[InstanceManager:lxc_stop]::Stopping LXC container.", InstanceLogMessage::SCOPE_PRIVATE, [
                    "command" => implode(' ',$command)
                ]);

                $process = new Process($command);
                try {
                    $process->mustRun();
                    $result=array(
                        "state" => InstanceStateMessage::STATE_STOPPED,
                        "uuid" => $lxc_name
                    );
                }
                catch (ProcessFailedException $exception) {
                    if (!str_contains($exception,$lxc_name." is not running")) {
                        $this->logger->error("LXC container stopping error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $lxc_name]);
                        $result=array(
                            "state" => InstanceStateMessage::STATE_ERROR,
                            "uuid" => $lxc_name,
                            "options" => null
                        );
                    }
                    else {
                        $this->logger->debug("[InstanceManager:lxc_stop]::LXC container didn't run :".$exception, InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $lxc_name]);
                        $result=array(
                            "state" => InstanceStateMessage::STATE_STOPPED,
                            "uuid" => $lxc_name,
                            "options" => null
                        );  
                    }
                }
            }
        }
        catch (ProcessFailedException $exception) {
            $this->logger->error("LXC container stat failed before to stop it ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $lxc_name]);
                        $result=array(
                            "state" => InstanceStateMessage::STATE_ERROR,
                            "uuid" => $lxc_name,
                            "options" => null
                        );
        }     
        
        return $result;
    }

    public function changePhysicalDeviceState($uuid, $deviceInstance, $action) {
        $model = $deviceInstance["device"]["outlet"]["pdu"]["model"];
        $brand = $deviceInstance["device"]["outlet"]["pdu"]["brand"];
        $ip = $deviceInstance["device"]["outlet"]["pdu"]["ip"];
        $outlet = $deviceInstance["device"]["outlet"]["outlet"];
        $uuid = $deviceInstance['uuid'];

         //get token
         $curl = curl_init();
         curl_setopt($curl, CURLOPT_URL, "http://10.22.9.34:5000/user/login");
         curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "POST");
         curl_setopt($curl, CURLOPT_POSTFIELDS,json_encode(["username"=>$this->pdu_api_login,"password"=>$this->pdu_api_password]));
         curl_setopt($curl, CURLOPT_HTTPHEADER, ["cachecontrol: no-cache", "Content-Type: application/json"]);
         curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
         $loginResponse = json_decode(curl_exec($curl), true);
         if (curl_errno($curl)) { 
             $loginResponse = null; 
             $this->logger->debug("curl Error connexion", InstanceLogMessage::SCOPE_PRIVATE, [
                 'instance' => $deviceInstance['uuid'],
                 'error' => "curl error: ".curl_error($curl)
                 ]);
         }
         else if (curl_getinfo($curl, CURLINFO_HTTP_CODE) != 200) {
            $loginResponse = null; 
            $this->logger->debug("http Error connexion", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $deviceInstance['uuid'],
                'error' => "Http request failed. Http code:  ".curl_getinfo($curl, CURLINFO_HTTP_CODE)
                ]);
         }
         curl_close($curl);
         if ($loginResponse != null) {
            $this->logger->debug("Connexion", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $deviceInstance['uuid'],
                'response' => $loginResponse
                ]);
            $authorization = "Bearer ".$loginResponse["access_token"];

            //get pdu list
            $curl = curl_init();
            curl_setopt($curl, CURLOPT_URL, "http://10.22.9.34:5000/pdu");
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "GET");
            curl_setopt($curl, CURLOPT_HTTPHEADER, ["cachecontrol: no-cache", "Authorization: ".$authorization]);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            $listPduResponse = json_decode(curl_exec($curl), true);
            if (curl_errno($curl)) { 
                $listPduResponse = null; 
                $this->logger->debug("Curl Error Pdu list", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid'],
                    "error" => curl_error($curl)
                ]);
            } 
            else if (curl_getinfo($curl, CURLINFO_HTTP_CODE) != 200) {
                $listPduResponse = null; 
                $this->logger->debug("Http Error Pdu list", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid'],
                    "error" => "Http request failed. Http code:  ".curl_getinfo($curl, CURLINFO_HTTP_CODE)
                ]);
            }
            curl_close($curl);
            if ($listPduResponse != null) {
                $this->logger->debug("list pdu", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid'],
                    'response' => $listPduResponse
                ]);
                $pduID = null;
                foreach ($listPduResponse as $pdu) {
                    if ($pdu['ip'] == $ip && strtolower($pdu['model']) == strtolower($model) && strtolower($pdu['vendor']['name']) == strtolower($brand)) {
                        $pduID = $pdu["id"];
                        break;
                    }
                }
                if ($pduID != null) {
                    //get pdu outlet status
                    $curl = curl_init();
                    curl_setopt($curl, CURLOPT_URL, "http://10.22.9.34:5000/pdu/".$pduID."/refresh");
                    curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "GET");
                    curl_setopt($curl, CURLOPT_HTTPHEADER, ["cachecontrol: no-cache", "Authorization: ".$authorization]);
                    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
                    $statusResponse = json_decode(curl_exec($curl), true);
                    if (curl_errno($curl)) { 
                        $statusResponse = null; 
                        $this->logger->debug("Curl Error outlet", InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $deviceInstance['uuid'],
                            "error" => "Curl error: ".curl_error($curl)
                            ]);
                    }
                    else if (curl_getinfo($curl, CURLINFO_HTTP_CODE) != 200) {
                        $statusResponse = null; 
                        $this->logger->debug("Http Error outlet", InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $deviceInstance['uuid'],
                            "error" => "Http request failed. Http code:  ".curl_getinfo($curl, CURLINFO_HTTP_CODE)
                            ]);
                    }
                    curl_close($curl);
                    if ($statusResponse != null) {
                        $this->logger->debug("refresh pdu", InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $deviceInstance['uuid'],
                            'response' => $statusResponse
                        ]);
                        $foundPDU = null;

                        foreach ($statusResponse['outlets'] as $pduOutlet) {
                            if ($pduOutlet["numero"] == $outlet) {
                                $foundPDU = ["id" => $statusResponse["id"], "ip" => $ip, "model" => $model, "brand" => $brand, "outletNumber" => $pduOutlet["numero"], "outletState" => $pduOutlet["state"]];
                                break;
                            }
                        }

                        if (($action == "start" && $foundPDU["outletState"] == false) || ($action == "stop" && $foundPDU["outletState"] == true)) {
                            //change pdu outlet status
                            if ($action == "start") {
                                $setState = true;
                            }
                            else {
                                $setState = false;
                            }
                            $curl = curl_init();
                            curl_setopt($curl, CURLOPT_URL, "http://10.22.9.34:5000/pdu/".$foundPDU['id']."/outlet/".$foundPDU['outletNumber']);
                            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "POST");
                            curl_setopt($curl, CURLOPT_POSTFIELDS,json_encode(["state"=>$setState]));
                            curl_setopt($curl, CURLOPT_HTTPHEADER, ["cachecontrol: no-cache", "Content-Type: application/json", "Authorization: ".$authorization]);
                            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
                            $statusChangedResponse = curl_exec($curl);
                            if (curl_errno($curl)) { 
                                $statusChangedResponse = null; 
                                $this->logger->debug("Curl State", InstanceLogMessage::SCOPE_PRIVATE, [
                                    'instance' => $deviceInstance['uuid'],
                                    "error" => "Curl error: ".curl_error($curl)
                                    ]);
                            }
                            else if (curl_getinfo($curl, CURLINFO_HTTP_CODE) != 200) {
                                $statusChangedResponse = null; 
                                $this->logger->debug("Http error state", InstanceLogMessage::SCOPE_PRIVATE, [
                                    'instance' => $deviceInstance['uuid'],
                                    "error" => "Http request failed. Http code:  ".curl_getinfo($curl, CURLINFO_HTTP_CODE)
                                    ]);
                            }
                            curl_close($curl);
                            $this->logger->debug("set state", InstanceLogMessage::SCOPE_PRIVATE, [
                                'instance' => $deviceInstance['uuid'],
                                'response' => $statusChangedResponse
                            ]);
                            if ($statusChangedResponse != null) {
                                if ($action == "start") {
                                    $result=array(
                                        "state" => InstanceStateMessage::STATE_STARTED,
                                        "uuid" => $deviceInstance['uuid'],
                                        "options" => null
                                    );
                                }
                                else {
                                    $result=array(
                                        "state" => InstanceStateMessage::STATE_STOPPED,
                                        "uuid" => $deviceInstance['uuid'],
                                        "options" => null
                                    );
                                }
                            }
                            else {
                                $changedStatus = ($action == "start") ? "started" : "stopped";
                                $this->logger->debug("Device instance has not been ".$changedStatus."!", InstanceLogMessage::SCOPE_PRIVATE, [
                                    'instance' => $deviceInstance['uuid'],
                                ]);

                                $result=array(
                                    "state" => InstanceStateMessage::STATE_ERROR,
                                    "uuid" => $deviceInstance['uuid'],
                                    "options" => null
                                );
                            }
                        }
                        else if (($action == "start" && $foundPDU["outletState"] == true) || ($action == "stop" && $foundPDU["outletState"] == false)){
                            if ($action == "start") {
                                $result=array(
                                    "state" => InstanceStateMessage::STATE_STARTED,
                                    "uuid" => $deviceInstance['uuid'],
                                    "options" => null
                                );
                            }
                            else {
                                $result=array(
                                    "state" => InstanceStateMessage::STATE_STOPPED,
                                    "uuid" => $deviceInstance['uuid'],
                                    "options" => null
                                );
                            }
                            
                        }
                        else {
                            $changedStatus = ($action == "start") ? "started" : "stopped";
                            $this->logger->debug("Could not find if the device is already ".$changedStatus, InstanceLogMessage::SCOPE_PRIVATE, [
                                'instance' => $deviceInstance['uuid'],
                            ]);

                            $result=array(
                                "state" => InstanceStateMessage::STATE_ERROR,
                                "uuid" => $deviceInstance['uuid'],
                                "options" => null
                            );
                        }
                    }
                    else {
                        $this->logger->debug("Could not request the device status", InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $deviceInstance['uuid'],
                        ]);

                        $result=array(
                            "state" => InstanceStateMessage::STATE_ERROR,
                            "uuid" => $deviceInstance['uuid'],
                            "options" => null
                        );
                    }
                    
                }
                else {
                    $this->logger->debug("The pdu is not found on the list", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $deviceInstance['uuid'],
                    ]);

                    $result=array(
                        "state" => InstanceStateMessage::STATE_ERROR,
                        "uuid" => $deviceInstance['uuid'],
                        "options" => null
                    );
                }
            }
            else {
                $this->logger->debug("Could not get the pdus list", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid'],
                ]);

                $result=array(
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $deviceInstance['uuid'],
                    "options" => null
                );
            }
        }
        else {
            $this->logger->debug("Authentication to the API failed", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $deviceInstance['uuid'],
            ]);

            $result=array(
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $deviceInstance['uuid'],
                "options" => null
            );
        }

         return $result;
    }

    public function connectToInternet(string $descriptor)
    {
        /** @var array $labInstance */
        $labInstance = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);

        if (!is_array($labInstance)) {
            // invalid json
            $this->logger->error("Invalid JSON was provided!", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);

            throw new BadDescriptorException($labInstance);
        }

        // The internet interface is a physical NIC : no OVS patch link, the lab is
        // connected to internet through NAT (one MASQUERADE rule per lab).
        $globalLabNetwork = $this->params->get('app.network.lab.cidr');
        $dataNetwork = $this->params->get('app.network.data.cidr');
        $bridgeInt = $this->params->get('app.network.lab.internet_interface');
        $bridgeIntGateway = $this->params->get('app.data.network.gateway');

        $bridge = $labInstance['bridgeName'];
        $labNetwork = new Network($labInstance['network']['ip']['addr'], $labInstance['network']['netmask']['addr']);
        $labNetworkCidr = (string) $labNetwork;
        $this->logger->debug("[InstanceManager:connectToInternet]::connectToInternet - Identify bridgeName in instance:".$bridge);

        IPTools::linkSet($bridge, IPTools::LINK_SET_UP);

        // Policy routing for this lab's subnet (table 4)
        if (!IPTools::ruleExists('from ' . $labNetworkCidr, 'lookup 4')) {
            IPTools::ruleAdd('from ' . $labNetworkCidr, 'lookup 4');
        }
        if (!IPTools::ruleExists('to ' . $labNetworkCidr, 'lookup 4')) {
            IPTools::ruleAdd('to ' . $labNetworkCidr, 'lookup 4');
        }
        // Return route for the lab's subnet in table 4 : the "from <lab> lookup 4"
        // rule above also forces the worker's own replies (source = the bridge IP,
        // inside the lab subnet) into table 4. Without this route they would fall
        // back on the default route (towards the ISP) instead of coming back to the
        // bridge, and the lab would get no answer (e.g. ping to its own gateway).
        if (!IPTools::routeExists($labNetworkCidr . ' dev ' . $bridge, 4)) {
            IPTools::routeAdd($labNetworkCidr . ' dev ' . $bridge, 4);
        }
        if (!IPTools::routeExists($dataNetwork . ' dev ' . $bridgeInt, 4)) {
            IPTools::routeAdd($dataNetwork . ' dev ' . $bridgeInt, 4);
        }
        if (!IPTools::routeExists('default via ' . $bridgeIntGateway, 4)) {
            IPTools::routeAdd('default via ' . $bridgeIntGateway, 4);
        }

        // Remove the "no internet" block rule (if any) so the lab can reach internet again
        $blockRule = Rule::create()
            ->setInInterface($bridge)
            ->setJump('DROP')
        ;
        if (IPTables::exists(IPTables::CHAIN_FORWARD, $blockRule)) {
            IPTables::delete(IPTables::CHAIN_FORWARD, $blockRule);
        }

        // One NAT MASQUERADE rule for this lab only (not NAT'ed towards other labs)
        $rule = Rule::create()
            ->setSource($labNetworkCidr)
            ->setOutInterface($bridgeInt)
            ->setDestination($globalLabNetwork)
            ->setDestinationNegated()
            ->setJump('MASQUERADE')
        ;

        if (!IPTables::exists(IPTables::CHAIN_POSTROUTING, $rule, 'nat')) {
            IPTables::append(
                IPTables::CHAIN_POSTROUTING,
                $rule,
                'nat'
            );
        }
    }

    public function disconnectFromInternet(string $descriptor)
    {
        /** @var array $labInstance */
        $labInstance = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);

        if (!is_array($labInstance)) {
            // invalid json
            $this->logger->error("Invalid JSON was provided!", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);

            throw new BadDescriptorException($labInstance);
        }

        $globalLabNetwork = $this->params->get('app.network.lab.cidr');
        $bridgeInt = $this->params->get('app.network.lab.internet_interface');

        $bridge = $labInstance['bridgeName'];
        $labNetwork = new Network($labInstance['network']['ip']['addr'], $labInstance['network']['netmask']['addr']);
        $labNetworkCidr = (string) $labNetwork;

        // Remove the NAT rule of this lab
        $rule = Rule::create()
            ->setSource($labNetworkCidr)
            ->setOutInterface($bridgeInt)
            ->setDestination($globalLabNetwork)
            ->setDestinationNegated()
            ->setJump('MASQUERADE')
        ;

        if (IPTables::exists(IPTables::CHAIN_POSTROUTING, $rule, 'nat')) {
            IPTables::delete(IPTables::CHAIN_POSTROUTING, $rule, 'nat');
        }

        // Isolation rule : drop every packet entering from the lab's bridge.
        $blockRule = Rule::create()
            ->setInInterface($bridge)
            ->setJump('DROP')
        ;

        $vpnNetworkCidr = $this->getVpnNetworkCidr();

        // The DROP rule MUST sit *below* the VPN ACCEPT rules, otherwise it
        // swallows everything the lab sends (including its replies to VPN users).
        // A plain "insert the DROP if it does not exist, then insert the ACCEPT
        // rules on top" is not enough : on the second disconnection (after a
        // reconnect, which only removes the DROP), the DROP is re-inserted at
        // position 1 ABOVE the ACCEPT rules that were left in place, and blocks
        // the whole lab. So the ACCEPT rules are always detached first, then the
        // three rules are re-installed in a deterministic order.
        if ($vpnNetworkCidr !== null) {
            $vpnToLabRule = Rule::create()
                ->setSource($vpnNetworkCidr)
                ->setOutInterface($bridge)
                ->setJump('ACCEPT')
            ;
            $labToVpnRule = Rule::create()
                ->setInInterface($bridge)
                ->setDestination($vpnNetworkCidr)
                ->setJump('ACCEPT')
            ;

            if (IPTables::exists(IPTables::CHAIN_FORWARD, $vpnToLabRule)) {
                IPTables::delete(IPTables::CHAIN_FORWARD, $vpnToLabRule);
            }
            if (IPTables::exists(IPTables::CHAIN_FORWARD, $labToVpnRule)) {
                IPTables::delete(IPTables::CHAIN_FORWARD, $labToVpnRule);
            }

            // Install the DROP, then push the ACCEPT rules above it (each insert
            // at position 1), giving : <labToVpn> <vpnToLab> <DROP> ...
            if (!IPTables::exists(IPTables::CHAIN_FORWARD, $blockRule)) {
                IPTables::insert(IPTables::CHAIN_FORWARD, $blockRule, null, 1);
            }
            IPTables::insert(IPTables::CHAIN_FORWARD, $vpnToLabRule, null, 1);
            IPTables::insert(IPTables::CHAIN_FORWARD, $labToVpnRule, null, 1);
        } elseif (!IPTables::exists(IPTables::CHAIN_FORWARD, $blockRule)) {
            IPTables::insert(IPTables::CHAIN_FORWARD, $blockRule, null, 1);
        }

        // The policy routing (ip rules + table 4 routes) of this lab's subnet is
        // deliberately kept after the disconnection :
        //   - the lab must still be routed so it stays reachable from the VPN
        //     network. Table 4 carries the VPN route installed at boot by
        //     bin/remotelabz-worker-network-up ; without the "from <lab> lookup 4"
        //     and "to <lab> lookup 4" rules the lab would fall back on the main
        //     table and the VPN path/return route would break ;
        //   - the table 4 routes for the data network and the default gateway are
        //     SHARED with every other lab. Removing them here (as it used to) took
        //     the gateway away from the labs that are still connected ;
        //   - the return route "<lab> dev <bridge>" is what lets the worker answer
        //     the lab (its replies are sourced from the bridge IP, inside the lab
        //     subnet, so they are caught by the "from <lab> lookup 4" rule).
        //
        // Isolation from Internet is enforced by the FORWARD DROP rule added above
        // and by the removal of this lab's NAT MASQUERADE rule : the lab cannot
        // leave its subnet anymore, except towards the VPN network.
        //
        // The per-lab entries (ip rules and table 4 route) are cleaned up when the
        // lab itself is deleted, see deleteLabInstance().
    }

    /**
     * VPN network in CIDR notation (e.g. "10.8.0.0/16").
     *
     * @return string|null null when the configuration is missing/invalid or when
     *                     it covers every address (0.0.0.0/0), in which case no
     *                     VPN allow rule must be installed.
     */
    private function getVpnNetworkCidr(): ?string
    {
        try {
            $vpnNetwork = new Network(
                $this->params->get('app.vpn.network'),
                $this->params->get('app.vpn.netmask')
            );
        } catch (\Exception $e) {
            $this->logger->error("[InstanceManager:getVpnNetworkCidr]::Invalid VPN network configuration.", InstanceLogMessage::SCOPE_PRIVATE, [
                'error' => $e->getMessage()
            ]);

            return null;
        }

        $vpnNetworkCidr = (string) $vpnNetwork;

        if ($vpnNetworkCidr === '' || $vpnNetworkCidr === '0.0.0.0/0') {
            return null;
        }

        return $vpnNetworkCidr;
    }

    /**
     * Path of the file persisting the local sharing state (per-group topologies and routes).
     */
    private function getSharedSecurityStateFile(): string
    {
        return $this->kernel->getProjectDir() . '/var/shared-security.json';
    }

    /**
     * Apply the sharing topology of one group received from the front (SecurityMessage).
     *
     * The group entry of the local state is atomically replaced, then the iptables
     * chain and the routes are rebuilt from the union of every group's local links,
     * so that messages of distinct groups never clobber each other.
     *
     * @param string $groupUuid Uuid of the group the topology belongs to (state key).
     * @param array $links List of links [{"a": {"uuid","network","workerIp"}, "b": {...}}, ...].
     */
    public function updateSharedSecurity(string $groupUuid, array $links): void
    {
        if ($groupUuid === '') {
            $this->logger->critical("[InstanceManager:updateSharedSecurity]::Missing group uuid in security message.");
            return;
        }

        // Load local state
        $stateFile = $this->getSharedSecurityStateFile();
        $state = [
            'groups' => [],
            'routes' => []
        ];
        if (file_exists($stateFile)) {
            $decoded = json_decode((string) file_get_contents($stateFile), true);
            if (is_array($decoded)) {
                if (isset($decoded['groups']) && is_array($decoded['groups'])) {
                    $state['groups'] = $decoded['groups'];
                }
                if (isset($decoded['routes']) && is_array($decoded['routes'])) {
                    $state['routes'] = $decoded['routes'];
                }
            }
        }

        // Replace this group's entry (empty links => remove the group and its rules)
        $links = array_values(array_filter($links, 'is_array'));
        if (empty($links)) {
            unset($state['groups'][$groupUuid]);
        } else {
            $state['groups'][$groupUuid] = ['links' => $links];
        }

        // Union of the links involving this worker, across every group
        $myIp = (string) $this->params->get('app.worker.ip');
        $rules = [];
        $desiredRoutes = [];
        foreach ($state['groups'] as $groupEntry) {
            if (!isset($groupEntry['links']) || !is_array($groupEntry['links'])) {
                continue;
            }
            foreach ($groupEntry['links'] as $link) {
                if (!isset($link['a'], $link['b']) || !is_array($link['a']) || !is_array($link['b'])) {
                    continue;
                }
                $a = $link['a'];
                $b = $link['b'];
                $netA = (string) ($a['network'] ?? '');
                $netB = (string) ($b['network'] ?? '');
                if ($netA === '' || $netB === '' || $netA === $netB) {
                    continue;
                }
                $aLocal = ((string) ($a['workerIp'] ?? '') === $myIp);
                $bLocal = ((string) ($b['workerIp'] ?? '') === $myIp);
                if (!$aLocal && !$bLocal) {
                    continue;
                }
                $key = ($netA < $netB) ? $netA . '|' . $netB : $netB . '|' . $netA;
                $rules[$key] = [$netA, $netB];

                // Cross-worker link: route the remote lab network via the remote worker
                if ($aLocal !== $bLocal) {
                    $remote = $aLocal ? $b : $a;
                    $remoteIp = (string) ($remote['workerIp'] ?? '');
                    $remoteNet = $aLocal ? $netB : $netA;
                    if ($remoteIp !== '' && $remoteNet !== '') {
                        $desiredRoutes[$remoteNet . ' via ' . $remoteIp] = true;
                    }
                }
            }
        }

        // Rebuild the global sharing chain
        IPTables::create_chain(static::SHARED_CHAIN);
        $jumpRule = Rule::create()->setJump(static::SHARED_CHAIN);
        if (!IPTables::exists(IPTables::CHAIN_FORWARD, $jumpRule)) {
            IPTables::append(IPTables::CHAIN_FORWARD, $jumpRule);
        }
        IPTables::flush_chain(static::SHARED_CHAIN);
        foreach ($rules as $pair) {
            list($netA, $netB) = $pair;
            IPTables::append(
                static::SHARED_CHAIN,
                Rule::create()
                    ->setSource($netA)
                    ->setDestination($netB)
                    ->setJump('ACCEPT')
            );
            IPTables::append(
                static::SHARED_CHAIN,
                Rule::create()
                    ->setSource($netB)
                    ->setDestination($netA)
                    ->setJump('ACCEPT')
            );
        }

        // Reconcile the routes against the persisted state
        $desired = array_keys($desiredRoutes);
        $previous = is_array($state['routes']) ? $state['routes'] : [];
        $keptRoutes = array_values(array_intersect($previous, $desired));

        foreach (array_diff($previous, $desired) as $route) {
            try {
                if (IPTools::routeExists($route)) {
                    IPTools::routeDelete($route);
                }
            } catch (\Exception $e) {
                $this->logger->critical("[InstanceManager:updateSharedSecurity]::Unable to delete route.", [
                    'route' => $route,
                    'exception' => $e,
                    'group' => $groupUuid
                ]);
                $keptRoutes[] = $route;
            }
        }

        foreach (array_diff($desired, $previous) as $route) {
            try {
                if (!IPTools::routeExists($route)) {
                    IPTools::routeAdd($route);
                }
                $keptRoutes[] = $route;
            } catch (\Exception $e) {
                $this->logger->critical("[InstanceManager:updateSharedSecurity]::Unable to add route.", [
                    'route' => $route,
                    'exception' => $e,
                    'group' => $groupUuid
                ]);
            }
        }

        $state['routes'] = array_values(array_unique($keptRoutes));

        // Persist state
        $stateDir = dirname($stateFile);
        if (!is_dir($stateDir)) {
            mkdir($stateDir, 0775, true);
        }
        file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));

        $this->logger->debug("[InstanceManager:updateSharedSecurity]::Shared security state updated.", [
            'group' => $groupUuid,
            'links' => count($links),
            'rules' => count($rules),
            'routes' => count($state['routes'])
        ]);
    }

    /**
     * reset a device specified by UUID.
     *
     * @param string $descriptor JSON representation of a device instance.
     * @param string $uuid UUID of the device instance to stop.
     * @throws ProcessFailedException When a process failed to run.
     * @return void
     */

    public function resetDeviceInstance(string $descriptor, string $uuid) {
        $deviceInstance = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);
        $result="";
        if ($deviceInstance['device']['virtuality'] == 0) {
            $response = $this->changePhysicalDeviceState($uuid, $deviceInstance, "stop");
            if ($response['state'] == InstanceStateMessage::STATE_STOPPED) {
                sleep(10);
                $response = $this->changePhysicalDeviceState($uuid, $deviceInstance, "start");
                if ($response['state'] == InstanceStateMessage::STATE_STARTED) {
                    $this->logger->info("Reset device requested.", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $deviceInstance['uuid']
    
                    ]);
                    $this->logger->info('Device is resetting', InstanceLogMessage::SCOPE_PUBLIC, [
                        'instance' => $deviceInstance['uuid']
                    ]);
    
                    $command = "expect ".$this->kernel->getProjectDir()."/scripts/reset-device.sh ".$this->kernel->getProjectDir()."/config/ssh/pass_server_ssh.txt ".$this->server_ssh. " " .$deviceInstance["device"]["ip"]. " ".$deviceInstance["device"]["port"];                    
                    $process = Process::fromShellCommandline($command);
                    $process->setTimeout(620);
                    try {
                        $this->logger->debug("real device resetting command: ".$command, InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $uuid
                            ]);
                            
                        $process->start();
    
                        $this->logger->debug("real device is resetting", InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $uuid
                            ]);
    
                        $process->wait();
                        $this->logger->debug("real device resetting output: ".$process->getOutput(), InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $uuid
                        ]);
                        $this->logger->info("Device reset successfully",InstanceLogMessage::SCOPE_PUBLIC,[
                            'instance' => $uuid
                        ]);
    
                    }
                    catch (ProcessTimedOutException $exception) {
                        $this->logger->error("process timeout !".$exception, InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $uuid
                        ]);
                        $this->logger->debug("real device resetting output: ".$process->getOutput(), InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $uuid
                        ]);
                        $this->logger->error("Error while resetting device",InstanceLogMessage::SCOPE_PUBLIC,[
                            'instance' => $uuid
                        ]);
                    }
                    
                    if (str_contains($process->getOutput(), "The reset is done")) {
                        $this->changePhysicalDeviceState($uuid, $deviceInstance, "stop");
                        $result=array(
                            "state" => InstanceStateMessage::STATE_RESET,
                            "uuid" => $deviceInstance['uuid'],
                            "options" => null
                        );
                        
                    }
                    else {
                        $result=array(
                            "state" => InstanceStateMessage::STATE_ERROR,
                            "uuid" => $deviceInstance['uuid'],
                            "options" => null
                        );
                    }
                    $pidProcess = Process::fromShellCommandline("ps aux | grep expect | grep '" . $deviceInstance["device"]["ip"] . " " . $deviceInstance["device"]["port"] . "' | grep -v grep | awk '{print $2}'");
    
                    try {
                        $pidProcess->mustRun();
                    }   catch (ProcessFailedException $exception) {
                        $this->logger->error("Process listing error to find expect error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE,
                        ['instance' => $uuid
                        ]);
                        $error=true;
                    }
    
                    $pidExpect = $pidProcess->getOutput();
                    if (!empty($pidExpect)) {
                        $pidExpect = explode("\n", $pidExpect);
    
                        foreach ($pidExpect as $pid) {
                            if (!empty($pid)) {
                                $pid = str_replace("\n", '', $pid);
                                $pidProcess = new Process(['kill', '-9', $pid]);
                                try {
                                    $pidProcess->mustRun();
                                }   catch (ProcessFailedException $exception) {
                                    $this->logger->error("Killing expect error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE,
                                    ['instance' => $uuid
                                    ]);
                                }
                                $this->logger->debug("Killing expect process", InstanceLogMessage::SCOPE_PRIVATE, [
                                    "PID" => $pid
                                ]);
                            }
                        }
                    }
    
                }
            }
            
        }
        else {
            if ($deviceInstance['device']['hypervisor']['name'] === 'lxc') {
                $this->logger->info('LXC container is resetting', InstanceLogMessage::SCOPE_PUBLIC, [
                    "image" => $deviceInstance['device']['operatingSystem']['name'],
                    'instance' => $deviceInstance['uuid']
                ]);
    
                $uuid = $deviceInstance["uuid"];
                $error=false;
    
                if ($this->lxc_exist($uuid)) {
                    $delete = $this->lxc_delete($uuid);
                    if($delete['state'] == InstanceStateMessage::STATE_DELETED) {
                        if (!$this->lxc_clone(basename($deviceInstance['device']['operatingSystem']['image']),$uuid)){
                            $this->logger->info("Device reset successfully",InstanceLogMessage::SCOPE_PUBLIC,[
                                'instance' => $deviceInstance['uuid']
                            ]);
                            $result=array(
                                "state" => InstanceStateMessage::STATE_RESET,
                                "uuid" => $deviceInstance['uuid'],
                                "options" => null
                            );
                        }
                        else {
                            $this->logger->info("Error in LXC clone process",InstanceLogMessage::SCOPE_PUBLIC,[
                                'instance' => $deviceInstance['uuid']
                            ]);
                            $result=array(
                                "state" => InstanceStateMessage::STATE_DELETED,
                                "uuid" => $deviceInstance['uuid'],
                                "options" => null
                            );
                            $error=true;
                        }
                    }
                    else {
                        $this->logger->info("Container has not been deleted",InstanceLogMessage::SCOPE_PUBLIC,[
                            'instance' => $deviceInstance['uuid']
                        ]);
                        $result=array(
                            "state" => InstanceStateMessage::STATE_STOPPED,
                            "uuid" => $deviceInstance['uuid'],
                            "options" => null
                        );
                        $error=true;
                    }
                }
                else {
                    $this->logger->info("Container does not exist",InstanceLogMessage::SCOPE_PUBLIC,[
                        'instance' => $deviceInstance['uuid']
                    ]);
                    $result=array(
                        "state" => InstanceStateMessage::STATE_STOPPED,
                        "uuid" => $deviceInstance['uuid'],
                        "options" => null
                    );
                    $error=true;
                }
            }
            else if ($deviceInstance['device']['hypervisor']['name'] === 'qemu') {
                $filesystem = new Filesystem();
    
                $img = [
                    "source" => $deviceInstance['device']['operatingSystem']['image']
                ];
    
                $download_ok=true;
                $this->logger->info('QEMU vm is resetting', InstanceLogMessage::SCOPE_PUBLIC, [
                    "image" => $deviceInstance['device']['operatingSystem']['name'],
                    'instance' => $deviceInstance['uuid']
                ]);
                $image_base=$this->kernel->getProjectDir() . "/images/" . basename($img["source"]);
                if ( !$filesystem->exists($image_base) ) {
                    $this->logger->info('Remote image is not in cache. Downloading...', InstanceLogMessage::SCOPE_PUBLIC, [
                        "image" => $img['source'],
                        'instance' => $deviceInstance['uuid']
                    ]);
    
                    if (filter_var($img["source"], FILTER_VALIDATE_URL)) {
                        $url=$img["source"];
                    }
                    else {
                        //The source uploaded on the front.
                        $url="https://".$this->front_ip."/uploads/images/".basename($img["source"]);
                    }
                    $this->logger->debug('Download image from url : ', InstanceLogMessage::SCOPE_PRIVATE, [
                        "image" => $img['source'],
                        'instance' => $deviceInstance['uuid']
                    ]);
                    $download_ok=$this->download_http_image($url,$deviceInstance['uuid'],"images");
                }
    
                if ($download_ok) {
    
                    $labUser = $deviceInstance['labInstance']['owner']['uuid'];
                    $ownedBy = $deviceInstance['labInstance']['ownedBy'];
                    $labInstanceUuid = $deviceInstance['labInstance']['uuid'];
    
                    $instancePath = $this->kernel->getProjectDir() . "/instances";
                    $instancePath .= ($ownedBy === 'group') ? '/group' : '/user';
                    $instancePath .= '/' . $labUser;
                    $instancePath .= '/' . $labInstanceUuid;
                    $instancePath .= '/' . $uuid;
    
                    $img['destination'] = $instancePath . '/' . basename($img['source']);
                    $img['source'] = $this->kernel->getProjectDir() . "/images/" . basename($img['source']);
    
                    if ($filesystem->exists($img['destination'])) {
                        $this->qemu_delete($deviceInstance['uuid'],$img['destination']);
                    }

                    $this->logger->info('Resetting image from source...', InstanceLogMessage::SCOPE_PUBLIC, [
                        'source' => $img['source'],
                        'destination' => $img['destination'],
                        'instance' => $deviceInstance['uuid']
                    ]);
    
                    if ($this->qemu_create_relative_img($img['source'], $img['destination'],$deviceInstance['uuid'])) {
                        $this->logger->info('VM image reset.', InstanceLogMessage::SCOPE_PUBLIC, [
                            'path' => $img['destination'],
                            'instance' => $deviceInstance['uuid']
                        ]);
    
                        $result=array(
                            "state" => InstanceStateMessage::STATE_RESET,
                            "uuid" => $deviceInstance['uuid'],
                            "options" => null
                        );
                    }
                    else {
                        $this->logger->error('VM image reset in error.', InstanceLogMessage::SCOPE_PUBLIC, [
                            'path' => $img['destination'],
                            'instance' => $deviceInstance['uuid']
                        ]);
                        $result=array(
                            "state" => InstanceStateMessage::STATE_ERROR,
                            "uuid" => $uuid,
                            "options" => null
                        );

                        $this->logger->debug("[InstanceManager:resetDeviceInstance]::Return error qemu_create_relative_img :", InstanceLogMessage::SCOPE_PRIVATE, [
                             "result" => $result
                        ]);
                        
                    }
                    
                }
                else {
                    $this->logger->error("Download QEMU image in error ! Perhaps, image file is too large", InstanceLogMessage::SCOPE_PUBLIC, [
                        'instance' => $deviceInstance['uuid']
                        ]);
                    $this->qemu_delete($deviceInstance['uuid'],$image_base);
                    $result=array(
                        "state" => InstanceStateMessage::STATE_ERROR,
                        "uuid" => $deviceInstance['uuid'],
                        "options" => null
                    );
                }
            }
        }
        
        $this->logger->debug("[InstanceManager:resetDeviceInstance]::Return error qemu_create_relative_img :", InstanceLogMessage::SCOPE_PRIVATE, [
                             "result" => $result
                        ]);
        return $result;
     }

    /**
     * Export an instance described by JSON descriptor for device instance specified by UUID.
     *
     * @param string $descriptor JSON representation of a lab instance.
     * @param string $uuid UUID of the device instance to export.
     * @throws ProcessFailedException When a process failed to run.
     * @return array ["state", "uuid", "options"=array("newOs_id", "newDevice_id", "new_os_name", "new_os_imagename")]
     */
    public function exportDeviceInstance(string $descriptor, string $uuid) {
        $this->logger->setUuid($uuid);
        $result="";
        $labInstance = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);
        $deviceInstance = array_filter($labInstance["deviceInstances"], function ($deviceInstance) use ($uuid) {
            return ($deviceInstance['uuid'] == $uuid && $deviceInstance['state'] == 'exporting');
        });

        //$this->logger->debug("Export device process, instance descriptor argument: ".$descriptor,InstanceLogMessage::SCOPE_PRIVATE);
        if (!count($deviceInstance)) {
            $this->logger->info("Device instance is already started. Aborting.", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $deviceInstance['uuid']
            ]);
            // instance is already started or whatever
            $result=array(
                "state" => InstanceStateMessage::STATE_STARTED,
                "uuid" => $deviceInstance['uuid'],
                "options" => array(
                "newOS_id" => $labInstance["newOS_id"],
                "newDevice_id" => $labInstance["newDevice_id"],
                "new_os_name" => $labInstance["new_os_name"],
                "new_os_imagename" => $labInstance["new_os_imagename"],
                "state" => InstanceActionMessage::ACTION_EXPORT_DEV,
                "workerIP" => $labInstance["workerIp"]
                    )
            );
        } else {
            $deviceIndex = array_key_first($deviceInstance);
            $deviceInstance = $deviceInstance[$deviceIndex];
        }

        try {
            $labUser = $labInstance['owner']['uuid'];
            $ownedBy = $labInstance['ownedBy'];
            $labInstanceUuid = $labInstance['uuid'];
            $img = [
                "source" => $deviceInstance['device']['operatingSystem']['image']
            ];
            $newImageName = $labInstance['new_os_imagename'];
        } catch (ErrorException $e) {
            throw new BadDescriptorException($labInstance, "", 0, $e);
        }
        
        $hypervisor=$deviceInstance['device']['operatingSystem']['hypervisor']['name'];
        $imagefilename=$newImageName;
        
        // Test here if hypervisor is qemu
        if ((strtolower($hypervisor) === "qemu") || (strtolower($hypervisor) === "file")) {
            $this->logger->debug("Qemu image exportation detected");
            $instancePath = $this->kernel->getProjectDir() . "/instances";
            $instancePath .= ($ownedBy === 'group') ? '/group' : '/user';
            $instancePath .= '/' . $labUser;
            $instancePath .= '/' . $labInstanceUuid;
            $instancePath .= '/' . $uuid;

            $imagePath = $this->kernel->getProjectDir() . "/images";

            $newImagePath = $imagePath . '/' . $imagefilename;
            $copyInstancePath = $instancePath . '/snap-' . basename($img["source"]);

            // Test if the image instance file exists. If the device has not been started before the export, the image instance doesn't exist.
                
            $filename=$instancePath . '/' . basename($img["source"]);
            $this->logger->debug("Test if image exist $filename",InstanceLogMessage::SCOPE_PRIVATE);
                
            if (file_exists($filename)) {
                $this->logger->info("Starting export image...", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $deviceInstance['uuid']
                ]);

                $command = [
                'cp',
                $imagePath . '/' . basename($img["source"]),
                $newImagePath
                ];

                $this->logger->debug("Copying base image.", InstanceLogMessage::SCOPE_PRIVATE, [
                    "command" => implode(' ',$command)
                ]);

                $process = new Process($command);
                $process->setTimeout(600);
                try {
                    $process->mustRun();
                }   catch (ProcessFailedException $exception) {
                    $this->logger->error("Copying QEMU image file error ! ", InstanceLogMessage::SCOPE_PRIVATE, $exception->getMessage());
                }

                $command = [
                    'cp',
                    $instancePath . '/' . basename($img["source"]),
                    $copyInstancePath
                ];

                $this->logger->debug("Copying backing image file.", InstanceLogMessage::SCOPE_PRIVATE, [
                    "command" => implode(' ',$command),
                    'instance' => $deviceInstance['uuid']
                ]);

                $process = new Process($command);
                $process->setTimeout(600);
                try {
                    $process->mustRun();
                }   catch (ProcessFailedException $exception) {
                    $this->logger->error("Copying QEMU image file error ! ", InstanceLogMessage::SCOPE_PRIVATE, ['instance' => $deviceInstance['uuid'], 'error' => $exception->getMessage()]);
                }

                $command = [
                    'qemu-img',
                    'rebase',
                    '-f','qcow2','-F','qcow2',
                    '-b',
                    $newImagePath,
                    $copyInstancePath
                ];

                $this->logger->debug("Rebasing backing and base image", InstanceLogMessage::SCOPE_PRIVATE, [
                    "command" => implode(' ',$command),
                    'instance' => $deviceInstance['uuid']

                ]);

                $process = new Process($command);
                $process->setTimeout(600);
                try {
                    $process->mustRun();
                }   catch (ProcessFailedException $exception) {
                    $this->logger->error("Export: Rebase QEMU process error ! ", InstanceLogMessage::SCOPE_PRIVATE, ['instance' => $deviceInstance['uuid'], 'error' => $exception->getMessage()]);
                }

                $command = [
                    'qemu-img',
                    'commit',
                    $copyInstancePath
                ];

                $this->logger->debug("Commit change on image.", InstanceLogMessage::SCOPE_PRIVATE, [
                    "command" => implode(' ',$command)
                ]);

                $process = new Process($command);
                $process->setTimeout(600);
                try {
                    $process->mustRun();
                }   catch (ProcessFailedException $exception) {
                    $this->logger->error("Export: QEMU commit error ! ", InstanceLogMessage::SCOPE_PRIVATE, ['instance' => $deviceInstance['uuid'], 'error' => $exception->getMessage()]);
                }

                $this->qemu_delete($deviceInstance['uuid'],$copyInstancePath);
            
                $this->logger->info("Image exported successfully!",InstanceLogMessage::SCOPE_PUBLIC,[
                    'instance' => $deviceInstance['uuid']
                ]);
                $result=array(
                    "state" => InstanceStateMessage::STATE_EXPORTED,
                    "uuid" => $deviceInstance['uuid'],
                    "options" => array(
                    "newOS_id" => $labInstance["newOS_id"],
                    "newDevice_id" => $labInstance["newDevice_id"],
                    "new_os_name" => $labInstance["new_os_name"],
                    "new_os_imagename" => $labInstance["new_os_imagename"],
                    "state" => InstanceActionMessage::ACTION_EXPORT_DEV,
                    "workerIP" => $labInstance["workerIp"],
                    "hypervisor" => $hypervisor
                    )
                );
            }
            else {
                $this->logger->info("You have to start at least one time the device !",InstanceLogMessage::SCOPE_PUBLIC,[
                    'instance' => $deviceInstance['uuid']
                    ]);

                $result=array(
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $deviceInstance['uuid'],
                    "options" => array(
                    "newOS_id" => $labInstance["newOS_id"],
                    "newDevice_id" => $labInstance["newDevice_id"],
                    "new_os_name" => $labInstance["new_os_name"],
                    "new_os_imagename" => $labInstance["new_os_imagename"],
                    "state" => InstanceActionMessage::ACTION_EXPORT_DEV,
                    "workerIP" => $labInstance["workerIp"],
                    "hypervisor" => $hypervisor,
                    "error_code" => 1
                    )
                );
            }
        }
        elseif ($hypervisor === "lxc") {
            $this->logger->debug("LXC device for export",InstanceLogMessage::SCOPE_PRIVATE,[
                'instance' => $deviceInstance['uuid']
                ]);
            if (!$this->lxc_exist($deviceInstance['uuid'])) {
                $this->logger->info("You have to start at least one time the device !",InstanceLogMessage::SCOPE_PUBLIC,[
                    'instance' => $deviceInstance['uuid']
                    ]);
                    
                // LXC container
                $result=array(
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $deviceInstance['uuid'],
                    "options" => array(
                        "newOS_id" => $labInstance["newOS_id"],
                        "newDevice_id" => $labInstance["newDevice_id"],
                        "new_os_name" => $labInstance["new_os_name"],
                        "new_os_imagename" => $labInstance["new_os_imagename"],
                        "state" => InstanceActionMessage::ACTION_EXPORT_DEV,
                        "workerIP" => $labInstance["workerIp"],
                        "hypervisor" => $hypervisor,
                        "error_code" => 1
                       )
                );
            }
            else {

                if (!$this->lxc_clone($deviceInstance['uuid'],basename($imagefilename,".img"))) {
                    $this->logger->info("New device created successfully",InstanceLogMessage::SCOPE_PUBLIC,[
                        'instance' => $deviceInstance['uuid']
                    ]);
                    
                    $deleteResult = $this->lxc_delete($deviceInstance['uuid']);

                    if ($deleteResult["state"] === InstanceStateMessage::STATE_ERROR) {
                        $this->logger->warning("Export succeeded but cleanup of source LXC container failed", InstanceLogMessage::SCOPE_PUBLIC, [
                            'instance' => $deviceInstance['uuid']
                        ]);
                        // decide: still report STATE_EXPORTED (clone worked, cleanup is secondary),
                        // or surface a distinct partial-failure state so the front end/ops know
                        // the old container is still on disk and needs manual removal.
                    }


                    $result=array(
                        "state" => InstanceStateMessage::STATE_EXPORTED,
                        "uuid" => $deviceInstance['uuid'],
                        "options" => array(
                            "newOS_id" => $labInstance["newOS_id"],
                            "newDevice_id" => $labInstance["newDevice_id"],
                            "new_os_name" => $labInstance["new_os_name"],
                            "new_os_imagename" => $labInstance["new_os_imagename"],
                            "state" => InstanceActionMessage::ACTION_EXPORT_DEV,
                            "workerIP" => $labInstance["workerIp"],
                            "hypervisor" => $hypervisor
                            )
                    );
                } else {
                    $this->logger->info("Error in LXC clone process",InstanceLogMessage::SCOPE_PUBLIC,[
                        'instance' => $deviceInstance['uuid']
                    ]);
                    $result=array(
                        "state" => InstanceStateMessage::STATE_ERROR,
                        "uuid" => $deviceInstance['uuid'],
                        "options" => array(
                            "newOS_id" => $labInstance["newOS_id"],
                            "newDevice_id" => $labInstance["newDevice_id"],
                            "new_os_name" => $labInstance["new_os_name"],
                            "new_os_imagename" => $labInstance["new_os_imagename"],
                            "state" => InstanceActionMessage::ACTION_EXPORT_DEV),
                            "workerIP" => $labInstance["workerIp"],
                            "hypervisor" => $hypervisor
                        );
                }
            }
        }
        else {
            $this->logger->info("You have to start at least one time the device !",InstanceLogMessage::SCOPE_PUBLIC,[
                'instance' => $deviceInstance['uuid']
                ]);
                
            // LXC container
            $result=array(
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $deviceInstance['uuid'],
                "options" => array(
                    "newOS_id" => $labInstance["newOS_id"],
                    "newDevice_id" => $labInstance["newDevice_id"],
                    "new_os_name" => $labInstance["new_os_name"],
                    "new_os_imagename" => $labInstance["new_os_imagename"],
                    "state" => InstanceActionMessage::ACTION_EXPORT_DEV,
                    "error_code" => 1,
                    "workerIP" => $labInstance["workerIp"],
                    "hypervisor" => $hypervisor
                    )
                );
        }
        return $result;
    }

    /**
     * Export an instance described by JSON descriptor for device instance specified by UUID.
     *
     * @param string $descriptor JSON representation of a lab instance.
     * @param string $uuid UUID of the device instance to export.
     * @throws ProcessFailedException When a process failed to run.
     * @return array ["state", "uuid", "options"=array("newOs_id", "newDevice_id", "new_os_name", "new_os_imagename")]
     */
    public function exportLabInstance(string $descriptor, string $uuid) {
        $this->logger->setUuid($uuid);
        $result="";
        $results = [];
        $error = false;
        $labInstance = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);
        foreach($labInstance['deviceInstances'] as $deviceInstance) {
            array_push($results, $this->exportDeviceInstance($descriptor, $deviceInstance['uuid']));
        }
        
        foreach($results as $result) {
            if ($result['state'] === InstanceStateMessage::STATE_ERROR) {
                $error = true;
            }
        }
        if ($error == true) {
            $result = $result=array(
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $deviceInstance['uuid'],
                "options" => array(
                "newOS_id" => $labInstance["newOS_id"],
                "newDevice_id" => $labInstance["newDevice_id"],
                "new_os_name" => $labInstance["new_os_name"],
                "new_os_imagename" => $labInstance["new_os_imagename"],
                "state" => InstanceActionMessage::ACTION_EXPORT_LAB)
            );
        }
        else {
            $result = $result=array(
                "state" => InstanceStateMessage::STATE_EXPORTED,
                "uuid" => $deviceInstance['uuid'],
                "options" => array(
                "newOS_id" => $labInstance["newOS_id"],
                "newDevice_id" => $labInstance["newDevice_id"],
                "new_os_name" => $labInstance["new_os_name"],
                "new_os_imagename" => $labInstance["new_os_imagename"],
                "state" => InstanceActionMessage::ACTION_EXPORT_LAB)
            );
        }
        
        return $result;
    }
    
    /**
     * Delete an image on the filesystem
     *
     * @param string $uuid uuid of the instance
     * @param string $file file in absolute path to delete
     * @throws ProcessFailedException When a process failed to run.
     * @return void
     */
    public function qemu_delete($uuid,$file){
    $command = [
        'rm',
        $file
    ];
    $this->logger->debug("[InstanceManager:qemu_delete]::Delete image.", InstanceLogMessage::SCOPE_PRIVATE, [
        "command" => implode(' ',$command)
    ]);

    $process = new Process($command);
    try {
        $process->mustRun();
    }   catch (ProcessFailedException $exception) {
        if (str_contains($exception->getMessage(),"No such file or directory")) {
            $this->logger->debug("[InstanceManager:qemu_delete]::QEMU image is already deleted", InstanceLogMessage::SCOPE_PRIVATE,[ 'instance' => $uuid]);
        }
        else {
            $this->logger->error("QEMU delete image in error", InstanceLogMessage::SCOPE_PRIVATE,[
                'instance' => $uuid,
                'error' => $exception->getMessage()
            ]);
        }
    }
}


    /**
     * Delete an instance described by JSON descriptor for device instance specified by UUID.
     *
     * @param string $descriptor JSON representation of a lab instance.
     * @param string $uuid UUID of the device instance to delete.
     * @throws BadDescriptorException When a process failed to run.
     * @return void
     */
    public function deleteDeviceInstance(string $descriptor, string $uuid) {
        $this->logger->setUuid($uuid);
        $labInstance = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);
        $this->logger->debug("JSON received in deleteDeviceInstance", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);

        if (!is_array($labInstance)) {
            // invalid json
            $this->logger->error("Invalid JSON was provided!", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);

            throw new BadDescriptorException($labInstance);
        }

        //Delete on filesystem : $labInstance[5]

    }

    /**
     * Delete the file or the container of an OS
     * @return Array("state","uuid","options"=array())
     */
    public function deleteOS(string $descriptor){
        $operatingSystem = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);
        if (!is_array($operatingSystem)) {
            $operatingSystem = [];
        }
        $this->logger->debug("[instanceManager:deleteOS]::JSON received in deleteOS",
            InstanceLogMessage::SCOPE_PRIVATE,
            ["instance" => $operatingSystem]
        );

        $name = (string) ($operatingSystem["os_imagename"] ?? "");
        $hypervisor = strtolower((string) ($operatingSystem["hypervisor"] ?? ""));

        //No uuid because we have no instance in this function
        $options = array(
                "os_imagename" => $name,
                "state" => InstanceActionMessage::ACTION_DELETEOS,
                "workerIP" => $operatingSystem["Worker_Dest_IP"] ?? null,
                "hypervisor" => $operatingSystem["hypervisor"] ?? null,
                "user_id" => $operatingSystem["user_id"] ?? null,
                );

        // Input validation : a bad name must never reach a shell command or a path
        $allowedExtensions = $hypervisor === "qemu" ? ['qcow2', 'img', 'raw', 'ova'] : null;
        if (!$this->isValidReferenceName($name, $allowedExtensions)) {
            $this->logger->error("[InstanceManager:deleteOS]::Invalid os_imagename", InstanceLogMessage::SCOPE_PRIVATE,
                ["instance" => $name]
            );
            return array("uuid"=>$name,"state"=>InstanceStateMessage::STATE_ERROR,
                "error" => true,
                "message" => "invalid os_imagename",
                "options" => $options + ["error" => "invalid os_imagename"]
                );
        }

        switch($hypervisor){
            case "qemu":
                // Idempotent: qemu_delete() is a no-op (logged) when the file
                // is already absent. The leftover .part is cleaned up too.
                $file = $this->kernel->getProjectDir()."/images/".$name;
                $this->qemu_delete("",$file);
                $this->qemu_delete("",$file.".part");
                break;
            case "lxc":
                // Idempotent: lxc_delete() is a no-op when the container is absent
                $this->lxc_delete($name);
                break;
            default:
                $this->logger->error("[InstanceManager:deleteOS]::Unknown hypervisor: ".$hypervisor, InstanceLogMessage::SCOPE_PRIVATE,
                    ["instance" => $name]
                );
                return array("uuid"=>$name,"state"=>InstanceStateMessage::STATE_ERROR,
                    "error" => true,
                    "message" => "unknown hypervisor",
                    "options" => $options + ["error" => "unknown hypervisor"]
                    );
        }

        return array("uuid"=>$name,"state"=>InstanceStateMessage::STATE_OS_DELETED ,
            "options" => $options
            );
    }

    /**
     * Delete the file or the container of an OS
     * @return Array("state","uuid","options"=array())
     */
    public function renameOS(string $descriptor, int $id){
        $error=false;
        $error_message="";
        $name_received = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);
        if (!is_array($name_received)) {
            $name_received = [];
        }
        $this->logger->debug("JSON received in renameOS", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $name_received]);
        
        $source=(string) $name_received['old_name'];
        $destination=(string) $name_received['new_name'];
        $hypervisor=(string) $name_received['hypervisor'];

        $this->logger->debug("new name", InstanceLogMessage::SCOPE_PRIVATE, ["hypervisor" => $hypervisor ,
    "source" => $source, "new_name" => $destination]);

        switch(strtolower($hypervisor)) {
            case "qemu":
                $this->logger->debug("[InstanceManager:renameOS]::Rename image qemu from ".$this->kernel->getProjectDir()."/images/".$source." to ".$this->kernel->getProjectDir()."/images/".$destination, InstanceLogMessage::SCOPE_PRIVATE, []);
                $sourcePath=$this->kernel->getProjectDir()."/images/".$source;
                $destinationPath=$this->kernel->getProjectDir()."/images/".$destination;
                if (!is_file($sourcePath)) {
                    $error=true;
                    $error_message="source image not found: ".$sourcePath;
                } elseif (file_exists($destinationPath)) {
                    $error=true;
                    $error_message="destination image already exists: ".$destinationPath;
                } else {
                    $this->qemu_rename($sourcePath,$destinationPath);
                }
                break;
            case "lxc":
                if (!$this->lxc_clone($source,$destination))
                    $this->lxc_destroy($source);
                else
                    $error=true;
                $error_message="LXC clone from ".$source." to ".$destination." failed";
                break;
            default:
                $error=true;
                $error_message="unknown hypervisor: ".$hypervisor;
                break;
        }
        if (!$error)
            //No uuid because we have no instance in this function
            return array("uuid"=>$id,"state"=>InstanceStateMessage::STATE_RENAMED ,"options"=> null);
        else
            return array("uuid"=>$id,"state"=>InstanceStateMessage::STATE_ERROR ,
            "error" => true,
            "message" => $error_message,
            "options"=> [
                "state" =>InstanceActionMessage::ACTION_RENAMEOS,
                "old_name" => $source,
                "new_name" => $destination,
                "error" => $error_message]
            );
    }

    /**
     * Function to destroy a LXC container
     * @param string $src_lxc_name Name of the LXC contianer to clone.
     * @return $error: true if error or false if no error
     */
    public function lxc_destroy(string $src_lxc_name){
        // Remove the logical disk before destroying the container
        $this->lxc_remove_disk($src_lxc_name);

        $error=null;
        $command = [
            'lxc-destroy',
            '-n',
            "$src_lxc_name"
        ];
        $this->logger->info("Destroy LXC container in progress", InstanceLogMessage::SCOPE_PUBLIC, [
            'instance' => $src_lxc_name]
        );
        $this->logger->debug("[InstanceManager:lxc_destroy]::Destroying LXC container.", InstanceLogMessage::SCOPE_PRIVATE, [
            "command" => implode(' ',$command)
        ]);

        $process = new Process($command);
        try {
            $process->mustRun();
            $error=false;
        }   catch (ProcessFailedException $exception) {
            $error=true;
            $this->logger->error("LXC container destroy is in error ! ", InstanceLogMessage::SCOPE_PUBLIC, [
                'error' => $exception->getMessage(),
                'instance' => $src_lxc_name
            ]);
        }
        if (!$error)
            $this->logger->info("LXC container destroyed successfully", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $src_lxc_name]);

        return $error;
    }

    /**
     * Setup LVM logical disk for an LXC container
     * Creates a logical volume and mounts it as the rootfs to isolate data
     *
     * @param string $uuid UUID of the LXC container
     * @param array $deviceInstance Device instance configuration
     * @param string $instancePath Path to the instance directory
     * @return void
     */
    private function lxc_setup_disk(string $uuid, array $deviceInstance, string $instancePath): void
    {
        try {
            $lvmVolumeGroup = 'rlz-vg';
            $lvmLV_Thin_Pool = 'rlz-lxc-pool';
            $lvmSize = $this->params->get('app.lxc.default_mindiskspace') . 'M';

            if (isset($deviceInstance['device']['operatingSystem']['flavorDisk']['disk'])) {
                $lvmSize = $deviceInstance['device']['operatingSystem']['flavorDisk']['disk'] . 'M';
            }
            
            $lvmName = 'lxc_' . $uuid;

            $this->logger->info("Creating LVM logical disk for LXC container", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $uuid,
                'volume_name' => $lvmName,
                'size' => $lvmSize,
            ]);

            // Note: no free-PE check on the volume group here. Volumes are
            // created as thin volumes in the rlz-lxc-pool thin pool, so a VG
            // with 0 free PE can still host new thin volumes (over-provisioning).
            // The pool's actual fill level must be monitored instead.

            $LV_EXISTS = Process::fromShellCommandline(
                'sudo lvs ' . escapeshellarg($lvmVolumeGroup . '/' . $lvmName) . ' >/dev/null 2>&1'
            );
            $LV_EXISTS->run();

            if ($LV_EXISTS->isSuccessful()) {
                $this->logger->info("Logical volume already exists for $uuid, skipping creation", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $uuid,
                    'volume_name' => $lvmName,
                ]);
            } else {
                $LV_CREATE_CMD = sprintf(
                    'sudo lvcreate -y -Wy --type thin -V %s --thinpool %s -n %s',
                    escapeshellarg($lvmSize),
                    escapeshellarg($lvmVolumeGroup . '/' . $lvmLV_Thin_Pool),
                    escapeshellarg($lvmName)
                );
                $this->logger->debug("[InstanceManager:lxc_setup_disk]::Creating logical volume.", InstanceLogMessage::SCOPE_PRIVATE, [
                    "command" => $LV_CREATE_CMD,
                    "instance" => $uuid,
                ]);

                $process = Process::fromShellCommandline($LV_CREATE_CMD);
                $process->setTimeout(120);
                $process->run();

                if (!$process->isSuccessful()) {
                    throw new \Exception('Failed to create logical volume: ' . $process->getErrorOutput());
                }

                $this->logger->info("Logical volume created successfully", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $uuid,
                    'volume_name' => $lvmName,
                ]);
            }

            $lvmMountPath = "/var/lib/lxc/{$uuid}/rootfs";
            $devPath = "/dev/{$lvmVolumeGroup}/{$lvmName}";

            $filesystem_check = Process::fromShellCommandline("sudo blkid -o value -s TYPE {$devPath} 2>/dev/null");
            $filesystem_check->run();
            if (!$filesystem_check->isSuccessful() || trim($filesystem_check->getOutput()) === '') {
                $MKFS_CMD = sprintf('sudo mkfs.ext4 -q %s', $devPath);
                $mkfsProcess = Process::fromShellCommandline($MKFS_CMD);
                $mkfsProcess->setTimeout(60);
                $mkfsProcess->run();
                if (!$mkfsProcess->isSuccessful()) {
                    throw new \Exception('Failed to create filesystem on logical volume: ' . $mkfsProcess->getErrorOutput());
                }
                $this->logger->info("Filesystem created on logical volume", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $uuid,
                    'volume_name' => $lvmName,
                ]);
            }

            $filesystem = new Filesystem();
            if (!$filesystem->exists($lvmMountPath)) {
                $filesystem->mkdir($lvmMountPath);
            }

            $MOUNT_CHECK = Process::fromShellCommandline("findmnt -n -o TARGET {$devPath} 2>/dev/null");
            $MOUNT_CHECK->run();

            if ($MOUNT_CHECK->isSuccessful() && trim($MOUNT_CHECK->getOutput()) !== '') {
                $this->logger->info("Logical volume already mounted, skipping mount", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $uuid,
                    'mount_point' => trim($MOUNT_CHECK->getOutput()),
                ]);
            } else {
                $MOUNT_CMD = sprintf('sudo mount %s %s', $devPath, $lvmMountPath);
                $mountProcess = Process::fromShellCommandline($MOUNT_CMD);
                $mountProcess->setTimeout(60);
                $mountProcess->run();

                if (!$mountProcess->isSuccessful()) {
                    throw new \Exception('Failed to mount logical volume: ' . $mountProcess->getErrorOutput());
                }

                $this->logger->info("Logical volume mounted successfully", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $uuid,
                    'mount_point' => $lvmMountPath,
                ]);
            }

            $this->logger->info("LVM disk setup completed for container", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $uuid,
                'volume_name' => $lvmName,
                'size' => $lvmSize,
                'mount_point' => $lvmMountPath,
            ]);
        } catch (\Exception $e) {
            $this->logger->error("Error setting up LVM disk for LXC container", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $uuid,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Remove LVM logical disk for an LXC container
     * Unmounts and destroys the logical volume
     *
     * @param string $src_lxc_name Name of the LXC container
     * @return void
     */
    private function lxc_remove_disk(string $src_lxc_name): void
    {
        try {
            $lvmVolumeGroup = 'rlz-vg';
            $lvmName = 'lxc_' . $src_lxc_name;
            $instancePath = "/var/lib/lxc/{$src_lxc_name}";
            $mountPoint = "$instancePath/rootfs";

            $this->logger->info("Removing LVM logical disk for LXC container", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $src_lxc_name,
                'volume_name' => $lvmName,
            ]);

            $filesystem = new Filesystem();
            if ($filesystem->exists($mountPoint)) {
                // The path may exist either as a real mount destination (the
                // instance LVM volume mounted at $mountPoint), as a plain
                // leftover directory, or inside the base /var/lib/lxc mount
                // (reference images live in /dev/mapper/rlz--vg-lib--lxc).
                // findmnt -T reports the deepest mount containing the path, so
                // we must check that the reported target is exactly $mountPoint
                // before unmounting.
                $findmntProcess = Process::fromShellCommandline(sprintf(
                    'findmnt --noheadings --target %s -o TARGET',
                    escapeshellarg($mountPoint)
                ));
                $findmntProcess->setTimeout(10);
                $findmntProcess->run();
                $foundTarget = trim($findmntProcess->getOutput());
                $isMountPoint = $findmntProcess->isSuccessful() && $foundTarget === $mountPoint;

                if (!$isMountPoint) {
                    $this->logger->debug("[InstanceManager:lxc_remove_disk]::No instance mount at mount point (base /var/lib/lxc mount or plain directory), skipping umount", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $src_lxc_name,
                        'found_target' => $foundTarget,
                    ]);
                } else {
                    $this->logger->debug("[InstanceManager:lxc_remove_disk]::Mounted Logical volume existing", InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $src_lxc_name,
                    ]);
                    $UNMOUNT_CMD = "sudo umount $mountPoint";
                    $umountProcess = Process::fromShellCommandline($UNMOUNT_CMD);
                    $umountProcess->setTimeout(60);
                    $umountProcess->run();

                    if ($umountProcess->isSuccessful()) {
                        $this->logger->info("Logical volume unmounted", InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $src_lxc_name,
                        ]);
                    } /*else {
                        // Retry with a lazy unmount as a fallback: if something still
                        // holds a reference open (e.g. a shell cwd, a leftover fd from
                        // a previous rsync/clone), a normal umount can report "busy".
                        $this->logger->warning("umount failed, retrying with lazy unmount (-l)", InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $src_lxc_name,
                            'error' => $umountProcess->getErrorOutput(),
                        ]);
                        $lazyUmount = Process::fromShellCommandline("sudo umount -l $mountPoint");
                        $lazyUmount->setTimeout(60);
                        $lazyUmount->run();

                        if ($lazyUmount->isSuccessful()) {
                            $this->logger->info("Logical volume unmounted (lazy)", InstanceLogMessage::SCOPE_PRIVATE, [
                                'instance' => $src_lxc_name,
                            ]);
                        } else {
                            $this->logger->error("Failed to unmount logical volume, lvremove will likely fail too", InstanceLogMessage::SCOPE_PRIVATE, [
                                'instance' => $src_lxc_name,
                                'error' => $lazyUmount->getErrorOutput(),
                            ]);
                        }
                    }*/
                }

                $lvsProcess = Process::fromShellCommandline(sprintf(
                    'sudo lvs --noheadings -o name %s/%s',
                    escapeshellarg($lvmVolumeGroup),
                    escapeshellarg($lvmName)
                ));
                $lvsProcess->setTimeout(10);
                $lvsProcess->run();
                $lvExists = $lvsProcess->isSuccessful() && trim($lvsProcess->getOutput()) !== '';

                if (!$lvExists) {
                    $this->logger->debug("[InstanceManager:lxc_remove_disk]::Logical volume does not exist, skipping lvremove", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $src_lxc_name,
                        'volume_name' => $lvmName,
                    ]);
                } else {
                    $LVREMOVE_CMD = sprintf(
                        'sudo lvremove -f %s/%s',
                        $lvmVolumeGroup,
                        $lvmName
                    );
                    $lvRemoveProcess = Process::fromShellCommandline($LVREMOVE_CMD);
                    $lvRemoveProcess->setTimeout(120);
                    $lvRemoveProcess->run();

                    if (!$lvRemoveProcess->isSuccessful()) {
                        $this->logger->warning("Failed to remove logical volume", InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $src_lxc_name,
                            'error' => $lvRemoveProcess->getErrorOutput(),
                        ]);
                    } else {
                        $this->logger->info("Logical volume removed successfully", InstanceLogMessage::SCOPE_PRIVATE, [
                            'instance' => $src_lxc_name,
                        ]);
                    }
                }
            } else 
            {
                $this->logger->debug("[InstanceManager:lxc_remove_disk]::No mounted Logical volume existing", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $src_lxc_name,
                ]);
            }
        } catch (\Exception $e) {
            $this->logger->error("Error removing LVM disk for LXC container", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $src_lxc_name,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Copy an image on the filesystem
     *
     * @param string $file file in absolute path to delete
     * @throws ProcessFailedException When a process failed to run.
     * @return void
     */
    public function qemu_rename($source,$destination){
        $command = [
            'mv',
            $source,
            $destination
        ];
        $this->logger->debug("[InstanceManager:qemu_rename]::Rename image.", InstanceLogMessage::SCOPE_PRIVATE, [
            "command" => implode(' ',$command)
        ]);
    
        $process = new Process($command);
        try {
            $process->mustRun();
        }   catch (ProcessFailedException $exception) {
            $this->logger->error("Export: QEMU rename image file ! ", InstanceLogMessage::SCOPE_PRIVATE,[
                'error' => $exception->getMessage(),
                'instance' => $source]);
        }
    }

    public function macgen(){
        $adress = '00';
        for ($i=0;$i<5;$i++) {
            $oct = strtoupper(dechex(mt_rand(0,255)));
            strlen($oct)<2 ? $adress .= ":0$oct" : $adress .= ":$oct"; 
        }
        return $adress;
    }

    /**
     * Strict validation of a reference file name (image/ISO/LXC template)
     * received in a message: basename only, never a path, never ".", "..",
     * and a safe character set. A name failing this check must never be
     * interpolated in a shell command or a filesystem path.
     *
     * @param string $name              Name to validate
     * @param array|null $allowedExtensions When not null, the file extension must be one of these (lowercase)
     */
    private function isValidReferenceName(string $name, ?array $allowedExtensions = null): bool
    {
        if ($name === '' || strlen($name) > 255) {
            return false;
        }
        if ($name === '.' || $name === '..' || basename($name) !== $name) {
            return false;
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $name) !== 1) {
            return false;
        }
        if ($allowedExtensions !== null) {
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($extension, $allowedExtensions, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Validate an LXC base template name: a safe reference name, and never a
     * UUID (lab instances are UUID-named containers and must never be
     * replicated or deleted by the file synchronisation).
     */
    private function isLxcTemplateName(string $name): bool
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $name)) {
            return false;
        }
        return $this->isValidReferenceName($name);
    }

    /**
     * Download a file over HTTP(S) with memory-safe streaming, Range-based
     * resume and atomic publication:
     *
     *  - the content is written directly to "<destination>.part" (CURLOPT_FILE,
     *    the whole file is never held in PHP memory),
     *  - an interrupted download is resumed with a "Range" header,
     *  - if the server answers 200 although a Range was requested, the .part is
     *    truncated and re-downloaded from zero (never concatenated),
     *  - the final size (and the SHA-256 hash when one was provided) are
     *    verified before the .part is atomically renamed to the final name.
     *
     * Idempotent: a final file already present with the expected size (and
     * hash when provided) is kept as-is.
     *
     * @param string      $url            Source URL
     * @param string      $destination    Final local path (the .part lives in the same directory)
     * @param int|null    $expectedSize   Expected size in bytes, when known
     * @param string|null $expectedSha256 Expected SHA-256 (case-insensitive), when known
     * @param string      $logUuid        Identifier used in the logs
     * @return array{size: int, sha256: string|null}
     * @throws \RuntimeException When the download cannot be completed or verified
     */
    private function download_file_streaming(string $url, string $destination, ?int $expectedSize = null, ?string $expectedSha256 = null, string $logUuid = ""): array
    {
        $filesystem = new Filesystem();
        $partialPath = $destination . '.part';

        // Idempotency : an already present final file is kept unless the
        // expected size/hash prove that it is corrupt or stale.
        if (is_file($destination)) {
            $size = filesize($destination);
            $valid = true;
            if ($expectedSize !== null && $size !== $expectedSize) {
                $valid = false;
            }
            if ($valid && $expectedSha256 !== null && hash_file('sha256', $destination) !== strtolower($expectedSha256)) {
                $valid = false;
            }
            if ($valid) {
                $this->logger->debug('[InstanceManager:download_file_streaming]::File already present and consistent, skipping the download.', InstanceLogMessage::SCOPE_PRIVATE, [
                    'path' => $destination,
                    'size' => $size,
                    'instance' => $logUuid,
                ]);
                return ['size' => $size, 'sha256' => $expectedSha256 !== null ? strtolower($expectedSha256) : null];
            }
            $this->logger->warning('[InstanceManager:download_file_streaming]::Existing file does not match the expected size/hash, re-downloading it.', InstanceLogMessage::SCOPE_PRIVATE, [
                'path' => $destination,
                'size' => $size,
                'expected_size' => $expectedSize,
                'instance' => $logUuid,
            ]);
            $filesystem->remove([$destination, $partialPath]);
        }

        $filesystem->mkdir(dirname($destination));

        $maxRetries = 3;
        $attempt = 0;
        $success = false;
        while ($attempt < $maxRetries && !$success) {
            $attempt++;
            $resumeOffset = $filesystem->exists($partialPath) ? (int) filesize($partialPath) : 0;
            if ($resumeOffset > 0) {
                $this->logger->info("Resuming download from byte {$resumeOffset} (attempt {$attempt}/{$maxRetries}).", InstanceLogMessage::SCOPE_PRIVATE, [
                    'path' => $destination,
                    'instance' => $logUuid,
                ]);
            } else {
                $this->logger->debug("[InstanceManager:download_file_streaming]::Starting fresh download (attempt {$attempt}/{$maxRetries}).", InstanceLogMessage::SCOPE_PRIVATE, [
                    'path' => $destination,
                    'instance' => $logUuid,
                ]);
            }

            $success = $this->download_with_range($url, $partialPath, $resumeOffset, $logUuid);

            if (!$success && $attempt < $maxRetries) {
                $finalSize = $filesystem->exists($partialPath) ? filesize($partialPath) : 0;
                $this->logger->warning("[InstanceManager:download_file_streaming]::Download attempt {$attempt} failed (partial: {$finalSize} bytes), retrying...", InstanceLogMessage::SCOPE_PRIVATE, [
                    'path' => $destination,
                    'instance' => $logUuid,
                ]);
            }
        }

        if (!$success) {
            $filesystem->remove($partialPath);
            throw new \RuntimeException("Download failed for {$url} after {$maxRetries} attempts");
        }

        $size = (int) filesize($partialPath);

        // Verify the final size before publishing the file
        if ($expectedSize !== null && $size !== $expectedSize) {
            $filesystem->remove($partialPath);
            throw new \RuntimeException("Downloaded size {$size} does not match the expected size {$expectedSize} for {$url}");
        }

        // Verify the hash only when one was provided (stays cheap on multi-GB files)
        $sha256 = null;
        if ($expectedSha256 !== null) {
            $sha256 = hash_file('sha256', $partialPath);
            if ($sha256 !== strtolower($expectedSha256)) {
                $filesystem->remove($partialPath);
                throw new \RuntimeException("SHA-256 hash mismatch for {$url}");
            }
        }

        // Atomic publication: same directory, so the rename is atomic
        $filesystem->rename($partialPath, $destination);

        $this->logger->info('[InstanceManager:download_file_streaming]::File downloaded successfully.', InstanceLogMessage::SCOPE_PUBLIC, [
            'path' => $destination,
            'size' => $size,
            'instance' => $logUuid,
        ]);

        return ['size' => $size, 'sha256' => $sha256];
    }

    // param string : type : must be image or iso
    private function get_filesize_download($url,$type) {
        
        $verify_ssl = (strpos($url, $this->front_ip) === false);
        
        $this->logger->debug('[InstanceManager:get_filesize_download]::Verify SSL ?', InstanceLogMessage::SCOPE_PRIVATE, [
            "url" => $url,
            "Verify_ssl" => $verify_ssl
        ]);

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_NOBODY, true);  // HEAD request uniquement
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);  // Suit les redirections automatiquement
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);  // Limite le nombre de redirections
        
        // Gestion SSL
        if (!$verify_ssl) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        } else {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        }
        
        curl_exec($ch);
        
        if (curl_errno($ch)) {
            $error = curl_error($ch);
            curl_close($ch);

            $this->logger->error('cURL error: ' . $error, InstanceLogMessage::SCOPE_PRIVATE, [
                "url" => $url,
                "verify_ssl" => $verify_ssl
            ]);

            throw new \RuntimeException('cURL error: ' . $error);
        }
        
        $fileSize = (float) curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        
        curl_close($ch);
        
        $this->logger->debug('[InstanceManager:get_filesize_download]::File size retrieved', InstanceLogMessage::SCOPE_PRIVATE, [
            "url" => $url,
            "fileSize" => $fileSize,
            "httpCode" => $httpCode
        ]);

        if ($httpCode != 200) {
            throw new \RuntimeException('HTTP request failed. Http code: ' . $httpCode);
        }
        
        if ($fileSize <= 0) {
            throw new \RuntimeException('Unable to determine file size');
        } 
        
        return $fileSize;

    }


    // $source : image source to download (external URL or front-uploaded file name)
    // $uuid : $uuid of the device that need this image
    // $type : string, must be "images" or "iso"
    //
    // Memory-safe: the file is streamed to "<name>.part" in the destination
    // directory (never held in PHP memory), resumed with HTTP Range, verified
    // (size) and atomically renamed. Idempotent: a file already present in the
    // cache is kept as-is.
    private function download_http_image($source,$uuid,$type){
        $isUrl = filter_var($source, FILTER_VALIDATE_URL);

         if ($isUrl) {
            $url = $source;
        } else {
            // Build URL from front server
            // Change to https with HAProxy because the 80 is used by OpenVPN
            $url = "https://" . $this->front_ip . "/uploads/" . $type . "/" . basename($source);
        }

        $image_dst=$this->kernel->getProjectDir() . "/".$type."/" . basename($source);

        if (is_file($image_dst)) {
            $this->logger->debug('[InstanceManager:download_http_image]::Image already in cache.', InstanceLogMessage::SCOPE_PRIVATE, [
                "image" => $source,
                'instance' => $uuid,
                "path" => $image_dst
            ]);
            return true;
        }

        // The HEAD size is used to verify the download; a failure is not fatal
        // (e.g. a chunked response without Content-Length).
        $expectedSize = null;
        try {
            $this->logger->debug('[InstanceManager:download_http_image]::Get size of the file : ', InstanceLogMessage::SCOPE_PRIVATE, [
                "url" => $url,
                'instance' => $uuid,
                "type" => $type
            ]);

            $fileSize = $this->get_filesize_download($url,$type);
            if ($fileSize > 0) {
                $expectedSize = (int) $fileSize;
            }

            $this->logger->info('The image size to download is '.round($fileSize/1048576, 2).'MB.', InstanceLogMessage::SCOPE_PUBLIC, [
                "image" => $source,
                'instance' => $uuid
            ]);
        } catch (\RuntimeException $e) {
            $this->logger->warning('Could not determine the remote file size, the size check will be skipped: ' . $e->getMessage(), InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $uuid,
                'image' => $source
            ]);
        }

        try {
            $this->download_file_streaming($url, $image_dst, $expectedSize, null, $uuid);
            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Image download failed: ' . $e->getMessage(), InstanceLogMessage::SCOPE_PUBLIC, [
                "source" => $source,
                'instance' => $uuid
            ]);
            return false;
        }
    }

    // $source : image source to download
    // $uuid : $uuid of the device that need this image
    private function download_http_image_old_version($source,$uuid,$context){
    // check image size
    $this->logger->debug('[InstanceManager:download_http_image_old_version]::download process : ', InstanceLogMessage::SCOPE_PRIVATE, [
        "image" => $source,
        'instance' => $uuid
    ]);
    $headers = get_headers($source, 1,$context);
    $this->logger->debug('[InstanceManager:download_http_image_old_version]::headers in download process : ', InstanceLogMessage::SCOPE_PRIVATE, [
        "headers" => $headers
    ]);
    $headers = array_change_key_case($headers);
    $fileSize = 0.0;
    if(isset($headers['content-length'])){
        // On 302 request, with http to https, content-length is an array !!
        // In that case, we take the second value
        if (is_array($headers['content-length']))
            $fileSize = (float) $headers['content-length'][1];
        else 
            $fileSize = (float) $headers['content-length'];
    }
    
    $this->logger->info('Image size is '.round($fileSize*1e-6, 2).'MB.', InstanceLogMessage::SCOPE_PUBLIC, [
        "image" => $source,
        'instance' => $uuid
    ]);
    
    $chunkSize = 1024 * 1024;
    $fd = fopen($source, 'rb',false, $context);
    $downloaded = 0.0;
    $lastNotification = 0.0;

    while (!feof($fd)) {
        $buffer = fread($fd, $chunkSize);
        $image_dst=$this->kernel->getProjectDir() . "/images/" . basename($source);
        file_put_contents($image_dst, $buffer, FILE_APPEND);
        if (ob_get_level() > 0)
            ob_flush();
        flush();
        clearstatcache();
        $downloaded = (float) filesize($this->kernel->getProjectDir() . "/images/" . basename($source));
        $downloadedPercent = floor(($downloaded/$fileSize) * 100.0);
        if ($downloadedPercent - $lastNotification >= 5.0) {
            $this->logger->info('Downloading image... '.$downloadedPercent.'%', InstanceLogMessage::SCOPE_PUBLIC, [
                "image" => $source,
                'instance' => $uuid
                ]);
            $lastNotification = $downloadedPercent;
        }
    }
    if ($downloaded === $fileSize) {
        $this->logger->info('Image download complete.', InstanceLogMessage::SCOPE_PUBLIC, [
                "image" => $source,
                'instance' => $uuid,
                'size_downloaded' => $downloaded,
                'size_origin' => $fileSize
                
        ]);
    
        $result=true;
    }
    else {
        $this->logger->error('Image download in error.', InstanceLogMessage::SCOPE_PUBLIC, [
            "image" => $source,
            'instance' => $uuid,
            'size_downloaded' => $downloaded,
            'size_origin' => $fileSize
            
        ]);
        $result=false;
    }
        fclose($fd);
    return $result;
    }

    //$deviceInstance : array
    // $result : port number is vnc is true otherwise return false
    private function isVNC($deviceInstance) {
        $result=false;
        foreach ($deviceInstance['controlProtocolTypeInstances'] as $control_protocol) {
            if (strtolower($control_protocol['controlProtocolType']['name'])==="vnc") {
                $result=$control_protocol['port'];
            }
        }
        return $result;
    }

    //$deviceInstance : array
    // $result : port number is vnc is true otherwise return false
    private function isSerial($deviceInstance) {
        $result=false;
        foreach ($deviceInstance['controlProtocolTypeInstances'] as $control_protocol) {
            if (strtolower($control_protocol['controlProtocolType']['name'])==="serial") {
                $result=$control_protocol['port'];
            }
        }
        return $result;
    }
    
    // $deviceInstance : array
    // $result : port number is vnc is true otherwise return false
    private function isLogin($deviceInstance) {
        $result=false;
        $port=false;
        foreach ($deviceInstance['controlProtocolTypeInstances'] as $control_protocol) {
            if (strtolower($control_protocol['controlProtocolType']['name'])==="login") {               
                $result=true;
                $port=$control_protocol['port'];
                break;
            }
        }
        $this->logger->debug('[InstanceManager:isLogin]::Login detected by isLogin function ?', InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $deviceInstance["uuid"],
            'result' => $result,
            'port' => $port
            ]);
        return $result ? $port : false;
    }

    private function getFreePort()
    {
        $process = new Process([ $this->kernel->getProjectDir().'/scripts/get-available-port.sh' ]);
        try {
            $process->mustRun();
        } catch (ProcessFailedException $exception) {
            return false;
        }
        
        return (int) $process->getOutput();
    }

    private function stop_device_qemu($uuid,$deviceInstance,$labInstance) {
        try {
            $bridgeName = $labInstance['bridgeName'];
        } catch (ErrorException $e) {
            $this->logger->error("Bridge name is missing!", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);
            throw new BadDescriptorException($labInstance, "", 0, $e);
        }

            try {
                $labUser = $labInstance['owner']['uuid'];
                $ownedBy = $labInstance['ownedBy'];
                $labInstanceUuid = $labInstance['uuid'];
            } catch (ErrorException $e) {
                throw new BadDescriptorException($labInstance, "", 0, $e);
            }
            if ($this->qemu_stop($uuid)) {
                $this->logger->info("QEMU VM stopped successfully", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $uuid]);
                $result=array(
                        "state" => InstanceStateMessage::STATE_STOPPED,
                        "uuid" => $uuid,
                        "options" => null
                    );
                // Stop ttyd (login)
                if ($this->isLogin($deviceInstance)) {
                    $this->ttyd_stop($uuid);
                }

                // Stop ttyd (serial)
                if ($this->isSerial($deviceInstance)) {
                    $this->ttyd_stop($uuid);
                }

                // Stop websockify (VNC)
                if ($this->isVNC($deviceInstance)) {
                    $this->websockify_stop($uuid);
                }
            }
            else {
                $this->logger->info("QEMU VM doesn't stop - Error !", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $uuid]);
                $result=array(
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $uuid,
                    "options" => null
                );
                
                }


                if ($vncPort=$this->isVNC($deviceInstance)) {
                    $vncAddress = "0.0.0.0";

                $process = Process::fromShellCommandline("ps aux | grep " . $vncAddress . ":" . $vncPort . " | grep websockify | grep -v grep | awk '{print $2}'");
                $error=false;
                try {
                    $process->mustRun();
                }   catch (ProcessFailedException $exception) {
                    $this->logger->error("Process listing error to find vnc error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE,
                    ['instance' => $uuid
                    ]);
                    $error=true;
                }
                if (!$error)
                    $pidWebsockify = $process->getOutput();
                $error=false;

                if (!empty($pidWebsockify)) {
                    $pidWebsockify = explode("\n", $pidWebsockify);

                    foreach ($pidWebsockify as $pid) {
                        if (!empty($pid)) {
                            $pid = str_replace("\n", '', $pid);
                            $process = new Process(['kill', '-9', $pid]);
                            try {
                                $process->mustRun();
                            }   catch (ProcessFailedException $exception) {
                                $this->logger->error("Killing websockify error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE,
                                ['instance' => $uuid
                                ]);
                            }
                            $this->logger->debug("Killing websockify process", InstanceLogMessage::SCOPE_PRIVATE, [
                                "PID" => $pid
                            ]);
                        }
                    }
                }
            }
            // Network interfaces

            foreach($deviceInstance['networkInterfaceInstances'] as $networkInterfaceInstance) {
                $networkInterface = $networkInterfaceInstance['networkInterface'];
                $networkInterfaceName = substr(str_replace(' ', '_', $networkInterface['name']), 0, 6) . '-' . substr($networkInterfaceInstance['uuid'], 0, 8);

                if (OVS::ovsPortExists($bridgeName, $networkInterfaceName)) {
                    OVS::portDelete($bridgeName, $networkInterfaceName, true);
                }

                if (IPTools::networkInterfaceExists($networkInterfaceName)) {
                    IPTools::linkSet($networkInterfaceName, IPTools::LINK_SET_DOWN);
                    $this->logger->debug("Interface ".$networkInterfaceName." set down");
                    IPTools::linkDelete($networkInterfaceName);
                    $this->logger->debug("Interface ".$networkInterfaceName." deleted");
                }
            }
        return $result;
    }

    private function stop_device_lxc($uuid,$deviceInstance,$labInstance) {
            $this->logger->debug("Device instance stopping LXC", InstanceLogMessage::SCOPE_PRIVATE, [
                'deviceInstance' => $deviceInstance
            ]);
            $result=$this->lxc_stop($uuid);
            if ($result['state']===InstanceStateMessage::STATE_STOPPED) {
                $this->logger->info("LXC container stopped successfully!", InstanceLogMessage::SCOPE_PUBLIC, [
                        'instance' => $deviceInstance['uuid']
                    ]);
                $result=array(
                        "state" => InstanceStateMessage::STATE_STOPPED,
                        "uuid" => $deviceInstance['uuid'],
                        "options" => null
                    );
            }
            else {
                $this->logger->error("LXC container stopped with error!", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $deviceInstance['uuid']]);
                $result=array("state" => InstanceStateMessage::STATE_ERROR,
                        "uuid"=>$deviceInstance['uuid'],
                        "options" => null);
            }

/*            if ($vncPort=$this->isLogin($deviceInstance)) {
                $vncAddress = "0.0.0.0";
                $cmd="ps aux | grep -i screen | grep ".$deviceInstance['uuid']." | grep -v grep | awk '{print $2}'";

                $this->logger->info("Find process ttyd command:".$cmd, InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance["uuid"]
                ]);
                $process = Process::fromShellCommandline($cmd);
                $error=false;
                try {
                    $process->mustRun();
                }   catch (ProcessFailedException $exception) {
                    $this->logger->error("Process listing error to find Login connexion error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE,
                        ['instance' => $deviceInstance['uuid']
                    ]);
                    $result=array("state" => InstanceStateMessage::STATE_ERROR,
                                    "uuid"=>$deviceInstance['uuid'],
                                    "options" => null);
                    $error=true;
                }
                if (!$error) {
                    $pidscreen = $process->getOutput();
                    $this->logger->debug("Process ttyd output :".$pidscreen, InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $deviceInstance["uuid"]
                    ]);
                }
                $error=false;

                if (!empty($pidscreen)) {
                    $pidscreen = explode("\n", $pidscreen);

                    foreach ($pidscreen as $pid) {
                        if (!empty($pid)) {
                            $pid = str_replace("\n", '', $pid);
                            $process = new Process(['kill', '-9', $pid]);
                            try {
                                $process->mustRun();
                            }   catch (ProcessFailedException $exception) {
                                $this->logger->error("Killing screen error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE, ['instance' => $deviceInstance['uuid']]);
                                $result=array("state" => InstanceStateMessage::STATE_ERROR,
                                    "uuid"=>$deviceInstance['uuid'],
                                    "options" => null);
                            }
                            $this->logger->debug("Killing screen process", InstanceLogMessage::SCOPE_PRIVATE, [
                                "PID" => $pid
                            ]);
                        }
                    }
                }
                
            }
                */

           /* $cmd = "tmux -S /tmp/tmux-remotelabz has-session -t admin-".$deviceInstance['uuid'];
            $process = Process::fromShellCommandline($cmd);
            $process->run();
            if ($process->getExitCode() == 0) {
                $cmd = "tmux -S /tmp/tmux-remotelabz kill-session -t admin-".$deviceInstance['uuid'];
                $process = Process::fromShellCommandline($cmd);
                try {
                    $process->mustRun();
                }   catch (ProcessFailedException $exception) {
                    $this->logger->error("Kill admin tmux session error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE,
                        ['instance' => $deviceInstance['uuid']
                    ]);
                    $result=array("state" => InstanceStateMessage::STATE_ERROR,
                                    "uuid"=>$deviceInstance['uuid'],
                                    "options" => null);
                    $error=true;
                }
            }

            $cmd = "tmux -S /tmp/tmux-remotelabz kill-session -t ".$deviceInstance['uuid'];
            $process = Process::fromShellCommandline($cmd);
            try {
                $process->mustRun();
            }   catch (ProcessFailedException $exception) {
                $this->logger->error("Kill tmux session error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE,
                    ['instance' => $deviceInstance['uuid']
                ]);
                $result=array("state" => InstanceStateMessage::STATE_ERROR,
                                "uuid"=>$deviceInstance['uuid'],
                                "options" => null);
                $error=true;
            }*/
        return $result;
    }

    private function stop_device_physical($uuid,$deviceInstance,$labInstance)
    {
        /*$this->logger->debug("Device instance stopping", InstanceLogMessage::SCOPE_PRIVATE, [
            'labInstance' => $labInstance
        ]);*/

        $result = $this->changePhysicalDeviceState($uuid, $deviceInstance, "stop");
        if ($result["state"] === InstanceStateMessage::STATE_STOPPED) {
            $this->logger->info("Device stopped successfully!", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $deviceInstance['uuid']]);
            $result=array(
                "state" => InstanceStateMessage::STATE_STOPPED,
                "uuid" => $deviceInstance['uuid'],
                "options" => null
            );
        }
        else {
            $this->logger->error("Device stopped with error!", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $deviceInstance['uuid']]);
            $result=array(
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $deviceInstance['uuid'],
                "options" => null
            );
        }

        $cmd="ps aux | grep -i screen | grep ".$deviceInstance['uuid']." | grep -v grep | awk '{print $2}'";

        $this->logger->info("Find process ttyd command:".$cmd, InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $deviceInstance["uuid"]
        ]);
        $process = Process::fromShellCommandline($cmd);
        $error=false;
        try {
            $process->mustRun();
        }   catch (ProcessFailedException $exception) {
            $this->logger->error("Process listing error to find Login connexion error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE,
                ['instance' => $deviceInstance['uuid']
            ]);
            $result=array("state" => InstanceStateMessage::STATE_ERROR,
                            "uuid"=>$deviceInstance['uuid'],
                            "options" => null);
            $error=true;
        }
        if (!$error) {
            $pidscreen = $process->getOutput();
            $this->logger->debug("Process ttyd output :".$pidscreen, InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $deviceInstance["uuid"]
            ]);
        }
        $error=false;

        if (!empty($pidscreen)) {
            $pidscreen = explode("\n", $pidscreen);

            foreach ($pidscreen as $pid) {
                if (!empty($pid)) {
                    $pid = str_replace("\n", '', $pid);
                    $process = new Process(['kill', '-9', $pid]);
                    try {
                        $process->mustRun();
                    }   catch (ProcessFailedException $exception) {
                        $this->logger->error("Killing screen error ! ".$exception, InstanceLogMessage::SCOPE_PRIVATE, ['instance' => $deviceInstance['uuid']]);
                        $result=array("state" => InstanceStateMessage::STATE_ERROR,
                            "uuid"=>$deviceInstance['uuid'],
                            "options" => null);
                    }
                    $this->logger->debug("Killing screen process", InstanceLogMessage::SCOPE_PRIVATE, [
                        "PID" => $pid
                    ]);
                }
            }
        }

        return $result;
    }

    public function ttyd_stop(string $instance): void
    {
        $unit = "ttyd-$instance";

        $this->stop_systemd_ttyd($instance,$unit);      

    }

    /**
     * Export an instance described by JSON descriptor for device instance specified by UUID.
     *
     * @param string $descriptor JSON representation of a lab instance.
     * @param string $uuid UUID of the device instance to export.
     * @throws ProcessFailedException When a process failed to run.
     * @return array ["state", "uuid", "options"=array("newOs_id", "newDevice_id", "new_os_name", "new_os_imagename")]
     */
    /**
     * Replicate a reference file (QEMU image, ISO or LXC base template) from
     * this worker to another worker (ACTION_COPY2WORKER_DEV, nightly sync).
     *
     * Routing is done on "file_type" when provided (new descriptors) and falls
     * back to "hypervisor" for the legacy descriptors.
     *
     * @return array Result array with state, uuid, and options
     */
    public function copy2worker(string $descriptor) {
        $os_to_copy = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);
        if (!is_array($os_to_copy)) {
            $os_to_copy = [];
        }

        $destIp = (string) ($os_to_copy["Worker_Dest_IP"] ?? "");
        $name   = (string) ($os_to_copy["os_imagename"] ?? "");
        $kind   = strtolower((string) ($os_to_copy["file_type"] ?? $os_to_copy["hypervisor"] ?? ""));

        $referenceId = $os_to_copy["reference_id"] ?? null;
        $revision    = $os_to_copy["revision"] ?? null;

        $this->logger->debug("[InstanceManager:copy2worker]::Enter in copy2worker process: " . $descriptor, InstanceLogMessage::SCOPE_PRIVATE);
        $this->logger->info("Receive request to copy " . $kind . " file " . $name . " to worker: " . $destIp, InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $name,
            "uuid" => $name,
            "options" => [
                "state" => InstanceActionMessage::ACTION_COPY2WORKER_DEV,
                "worker_dest_ip" => $destIp
            ]
        ]);

        // Common ack options (echoed back in every InstanceStateMessage)
        $fileType = match ($kind) {
            "iso" => "iso",
            "lxc" => "lxc",
            "qemu", "image" => "image",
            default => null,
        };
        $baseOptions = [
            "state" => InstanceActionMessage::ACTION_COPY2WORKER_DEV,
            "worker_dest_ip" => $destIp,
        ];
        if ($fileType !== null) {
            $baseOptions["file_type"] = $fileType;
        }
        if ($name !== "") {
            $baseOptions["filename"] = $name;
        }
        if ($referenceId !== null) {
            $baseOptions["reference_id"] = $referenceId;
        }
        if ($revision !== null) {
            $baseOptions["revision"] = $revision;
        }

        $errorResult = function (string $message) use ($baseOptions, $name) {
            $this->logger->error("[InstanceManager:copy2worker]::{$message}", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $name,
                'worker_dest_ip' => $baseOptions['worker_dest_ip'],
            ]);
            return [
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $name,
                "error" => true,
                "message" => $message,
                "options" => $baseOptions + ["error" => $message],
            ];
        };

        // Input validation : a bad name or address must never reach a shell command
        if (filter_var($destIp, FILTER_VALIDATE_IP) === false) {
            return $errorResult("invalid Worker_Dest_IP");
        }

        $result = null;
        switch (true) {
            case in_array($kind, ["qemu", "image"], true):
                if (!$this->isValidReferenceName($name, ['qcow2', 'img', 'raw', 'ova'])) {
                    return $errorResult("invalid os_imagename");
                }
                $result = $this->copy2worker_file($os_to_copy, $baseOptions, "image");
                break;

            case $kind === "iso":
                if (!$this->isValidReferenceName($name, ['iso'])) {
                    return $errorResult("invalid os_imagename");
                }
                $result = $this->copy2worker_file($os_to_copy, $baseOptions, "iso");
                break;

            case $kind === "lxc":
                if (!$this->isLxcTemplateName($name)) {
                    return $errorResult("invalid LXC template name");
                }
                $result = $this->copy2worker_lxc($os_to_copy, $baseOptions);
                break;

            default:
                $this->logger->error("Copy process in error, unknown kind: " . $kind, InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $name,
                    'worker_dest_ip' => $destIp,
                ]);
                $result = [
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $name,
                    "error" => true,
                    "message" => "unknow hypervisor",
                    "options" => $baseOptions + ["error" => "unknow hypervisor"],
                ];
                break;
        }

        $this->logger->debug("[InstanceManager:copy2worker]::Return value at end of this function:", InstanceLogMessage::SCOPE_PRIVATE, $result);

        return $result;
    }

    /**
     * Replicate a QEMU image or an ISO to another worker with an atomic copy:
     * the file is rsync'd to "<name>.part" on the destination, its size is
     * verified, and only then it is renamed to its final name (the .part is
     * never listed by /os, so an interrupted copy is not seen as present).
     *
     * Idempotent: a destination file already present with the same size is
     * left untouched.
     *
     * @param array  $os_to_copy  Decoded descriptor
     * @param array  $baseOptions Common ack options built by copy2worker()
     * @param string $kind        "image" or "iso"
     */
    private function copy2worker_file(array $os_to_copy, array $baseOptions, string $kind): array
    {
        $name   = (string) $os_to_copy["os_imagename"];
        $destIp = (string) $os_to_copy["Worker_Dest_IP"];
        $state  = $kind === "iso" ? InstanceStateMessage::STATE_ISO_COPIED : InstanceStateMessage::STATE_OS_COPIED;

        $ssh_user       = $this->getParameter('app.ssh.worker.user');
        $privateKeyFile = $this->getParameter('app.ssh.worker.privatekey');
        $start          = microtime(true);

        $dirName    = $kind === "iso" ? "iso" : "images";
        $local_file = $this->kernel->getProjectDir() . "/{$dirName}/" . $name;

        // The source file must exist on this worker (it is the seed of the copy)
        if (!is_file($local_file)) {
            $message = "source file {$local_file} does not exist on this worker, cannot copy to {$destIp}";
            $this->logger->error("[InstanceManager:copy2worker_file]::{$message}", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $name,
                'worker_dest_ip' => $destIp,
            ]);
            return [
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $name,
                "error" => true,
                "message" => $message,
                "options" => $baseOptions + ["error" => $message],
            ];
        }
        $localSize = filesize($local_file);

        // One concurrent copy per (destination, file)
        $lockDir = $this->install_directory . '/var/run/copy2worker';
        (new Filesystem())->mkdir($lockDir);
        $lockHandle = fopen($lockDir . '/' . md5($destIp . '/' . $name) . '.lock', 'c');
        if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
            if (is_resource($lockHandle)) {
                fclose($lockHandle);
            }
            $message = "another copy of {$name} to {$destIp} is already in progress";
            $this->logger->warning("[InstanceManager:copy2worker_file]::{$message}", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $name,
                'worker_dest_ip' => $destIp,
            ]);
            return [
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $name,
                "error" => true,
                "message" => $message,
                "options" => $baseOptions + ["error" => $message],
            ];
        }

        try {
            // Standard install: the same absolute path on every worker
            $remotePath = $local_file;
            $remoteDir  = dirname($remotePath);

            // Idempotency: same size already present on the destination → nothing to do
            $res = $this->remoteSh($ssh_user, $destIp, $privateKeyFile, 'stat -c %s ' . escapeshellarg($remotePath) . ' 2>/dev/null');
            if ($res['success'] && (int) trim($res['output']) === $localSize) {
                $this->logger->info("File {$name} already present with the same size on {$destIp}, nothing to copy.", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $name,
                    'worker_dest_ip' => $destIp,
                    'size' => $localSize,
                ]);
                return [
                    "state" => $state,
                    "uuid" => $name,
                    "error" => false,
                    "message" => "already present",
                    "options" => $baseOptions + ["size" => $localSize],
                ];
            }

            // Destination free-space check (best effort: a check failure is not fatal).
            // No shell pipe here: piping to tail would mask a df failure (tail exits 0),
            // leaving an empty output that the comparison would treat as "0 bytes free"
            // and fail the copy with a bogus "not enough free space" error.
            $dfRes   = $this->remoteSh($ssh_user, $destIp, $privateKeyFile, 'df -P -B1 ' . escapeshellarg($remoteDir));
            $dfLines = array_values(array_filter(array_map('trim', explode("\n", $dfRes['output']))));
            $dfLast  = !empty($dfLines) ? array_map('trim', explode(' ', end($dfLines))) : [];
            $available = (isset($dfLast[3]) && is_numeric($dfLast[3])) ? (int) $dfLast[3] : null;

            if ($available !== null && $available < $localSize) {
                $message = "not enough free space on {$destIp} (needed: {$localSize} bytes, available: {$available} bytes)";
                $this->logger->error("[InstanceManager:copy2worker_file]::{$message}", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $name,
                    'worker_dest_ip' => $destIp,
                ]);
                return [
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $name,
                    "error" => true,
                    "message" => $message,
                    "options" => $baseOptions + ["error" => $message],
                ];
            }
            if ($available === null) {
                $this->logger->debug("[InstanceManager:copy2worker_file]::free space check on {$destIp} unavailable, skipping it (df output: " . $dfRes['output'] . ")", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $name,
                    'worker_dest_ip' => $destIp,
                ]);
            }

            // rsync to <name>.part (--partial keeps an interrupted transfer resumable)
            $this->logger->info("Send {$local_file} file via rsync to {$destIp}:{$remotePath}.part", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $name,
                'uuid' => $name,
                'worker_dest_ip' => $destIp,
            ]);

            $ssh_options = '-o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o BatchMode=yes';
            $command = sprintf(
                'sudo rsync -az --partial -e "ssh -i %s %s" %s %s:%s',
                escapeshellarg($privateKeyFile),
                $ssh_options,
                escapeshellarg($local_file),
                escapeshellarg($ssh_user . '@' . $destIp),
                escapeshellarg($remotePath . '.part')
            );

            // Long timeout by default, overridable through the descriptor
            $timeout = isset($os_to_copy['timeout']) ? max(60, (int) $os_to_copy['timeout']) : 3600;
            $process = Process::fromShellCommandline($command);
            $process->setTimeout($timeout);
            try {
                $process->run(function ($type, $buffer) use ($name, $kind) {
                    $this->logger->debug("[InstanceManager:copy2worker_file]::{$kind} RSYNC: " . $buffer, InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $name,
                    ]);
                });
                if (!$process->isSuccessful()) {
                    throw new ProcessFailedException($process);
                }
            } catch (ProcessTimedOutException $exception) {
                $message = "copy of {$name} to {$destIp} timed out after {$timeout}s";
                $this->logger->error("[InstanceManager:copy2worker_file]::{$message}", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $name,
                    'worker_dest_ip' => $destIp,
                ]);
                return [
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $name,
                    "error" => true,
                    "message" => $message,
                    "options" => $baseOptions + ["error" => $message],
                ];
            } catch (ProcessFailedException $exception) {
                $message = trim($exception->getProcess()->getOutput() . $exception->getProcess()->getErrorOutput());
                $this->logger->error("Error in remote {$kind} file copy to {$destIp} ! ", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $name,
                    'worker_dest_ip' => $destIp,
                    'error' => $message,
                ]);
                return [
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $name,
                    "error" => true,
                    "message" => $message,
                    "options" => $baseOptions + ["error" => $message],
                ];
            }

            // Verify the size of the .part on the destination before publishing it
            $res = $this->remoteSh($ssh_user, $destIp, $privateKeyFile, 'stat -c %s ' . escapeshellarg($remotePath . '.part') . ' 2>/dev/null');
            if (!$res['success'] || (int) trim($res['output']) !== $localSize) {
                $message = "size mismatch after the copy of {$name} to {$destIp} (expected {$localSize} bytes, got " . trim($res['output']) . ")";
                $this->logger->error("[InstanceManager:copy2worker_file]::{$message}", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $name,
                    'worker_dest_ip' => $destIp,
                ]);
                return [
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $name,
                    "error" => true,
                    "message" => $message,
                    "options" => $baseOptions + ["error" => $message],
                ];
            }

            // Atomic publication: rename .part → final name (same filesystem)
            $res = $this->remoteSh($ssh_user, $destIp, $privateKeyFile, 'mv ' . escapeshellarg($remotePath . '.part') . ' ' . escapeshellarg($remotePath));
            if (!$res['success']) {
                $message = "could not publish {$name} on {$destIp}: " . $res['output'];
                $this->logger->error("[InstanceManager:copy2worker_file]::{$message}", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $name,
                    'worker_dest_ip' => $destIp,
                ]);
                return [
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $name,
                    "error" => true,
                    "message" => $message,
                    "options" => $baseOptions + ["error" => $message],
                ];
            }

            $this->logger->info("{$kind} file {$name} copied to {$destIp}", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $name,
                'worker_dest_ip' => $destIp,
                'size' => $localSize,
                'elapsed_s' => round(microtime(true) - $start, 2),
            ]);

            return [
                "state" => $state,
                "uuid" => $name,
                "error" => false,
                "message" => "OK",
                "options" => $baseOptions + ["size" => $localSize],
            ];
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /**
     * Replicate an LXC base template to another worker (tar + rsync + SSH).
     *
     * Idempotent: a template already present on the destination is left
     * untouched (no useless destroy/recreate).
     *
     * @param array $os_to_copy  Decoded descriptor
     * @param array $baseOptions Common ack options built by copy2worker()
     */
    private function copy2worker_lxc(array $os_to_copy, array $baseOptions): array
    {
        $name   = (string) $os_to_copy["os_imagename"];
        $destIp = (string) $os_to_copy["Worker_Dest_IP"];

        $ssh_user       = $this->getParameter('app.ssh.worker.user');
        $ssh_password   = $this->getParameter('app.ssh.worker.passwd');
        $publicKeyFile  = $this->getParameter('app.ssh.worker.publickey');
        $privateKeyFile = $this->getParameter('app.ssh.worker.privatekey');
        $start          = microtime(true);

        // The template must exist locally (it is the seed of the copy)
        if (!is_dir('/var/lib/lxc/' . $name)) {
            $message = "source LXC template {$name} does not exist on this worker, cannot copy to {$destIp}";
            $this->logger->error("[InstanceManager:copy2worker_lxc]::{$message}", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $name,
                'worker_dest_ip' => $destIp,
            ]);
            return [
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $name,
                "error" => true,
                "message" => $message,
                "options" => $baseOptions + ["error" => $message],
            ];
        }

        // Free-space check on this worker (best effort): the tarball of the
        // template is written locally before being rsync'd.
        $du   = trim((string) shell_exec('sudo du -sb /var/lib/lxc/' . escapeshellarg($name) . ' 2>/dev/null | cut -f1'));
        $free = trim((string) shell_exec('df -P --output=avail -B1 /var/lib/lxc 2>/dev/null | tail -n 1'));
        if ($du !== '' && $free !== '' && (int) $free < (int) $du) {
            $message = "not enough free space on this worker to pack the LXC template {$name} (needed: {$du} bytes, available: {$free} bytes)";
            $this->logger->error("[InstanceManager:copy2worker_lxc]::{$message}", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $name,
                'worker_dest_ip' => $destIp,
            ]);
            return [
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $name,
                "error" => true,
                "message" => $message,
                "options" => $baseOptions + ["error" => $message],
            ];
        }

        try {
            $connection = $this->sshService->connect($destIp, "22", $ssh_user, $ssh_password, $publicKeyFile, $privateKeyFile);
        } catch (\Throwable $e) {
            $message = "cannot connect to {$destIp}: " . $e->getMessage();
            $this->logger->error("[InstanceManager:copy2worker_lxc]::{$message}", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $name,
                'worker_dest_ip' => $destIp,
            ]);
            return [
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $name,
                "error" => true,
                "message" => $message,
                "options" => $baseOptions + ["error" => $message],
            ];
        }

        try {
            // Idempotency: the template is already on the destination
            $res = $this->remoteExec($connection, 'sudo lxc-ls -1 2>/dev/null');
            $containers = $res['success'] ? array_map('trim', explode("\n", $res['output'])) : [];
            if (in_array($name, $containers, true)) {
                $destConfig = "/var/lib/lxc/{$name}/config";
                $macCheck = $this->remoteExec(
                    $connection,
                    'sudo grep -Eq ' . escapeshellarg('^[[:space:]]*lxc\.net\.0\.hwaddr[[:space:]]*=') . ' ' . escapeshellarg($destConfig)
                );
                if ($macCheck['success']) {
                    $this->logger->info("LXC template {$name} already present on {$destIp}, nothing to copy.", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $name,
                        'worker_dest_ip' => $destIp,
                    ]);
                    return [
                        "state" => InstanceStateMessage::STATE_OS_COPIED,
                        "uuid" => $name,
                        "error" => false,
                        "message" => "already present",
                        "options" => $baseOptions,
                    ];
                }
                $this->logger->info("LXC template {$name} present on {$destIp} but incomplete (missing hwaddr), recreating it.", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $name,
                    'worker_dest_ip' => $destIp,
                ]);
            }

            $result_lxc = $this->Destroy_Remote_LXC($connection, $destIp, $name);
            if ($result_lxc["error"]) {
                $this->logger->error("Error in remote LXC destroy ! ", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $name,
                    "uuid" => $name,
                    "options" => [
                        "state" => InstanceActionMessage::ACTION_COPY2WORKER_DEV,
                        "error" => $result_lxc["message"],
                        "worker_dest_ip" => $destIp
                    ]
                ]);
                return [
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $name,
                    "error" => true,
                    "message" => $result_lxc["message"],
                    "options" => $baseOptions + ["error" => $result_lxc["message"]],
                ];
            }

            $result_lxc = $this->Create_Remote_LXC($connection, $destIp, $name, $ssh_user, $privateKeyFile);
            if ($result_lxc["error"]) {
                $this->logger->error("Error in remote LXC creation ! ", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $name,
                    "options" => [
                        "state" => InstanceActionMessage::ACTION_COPY2WORKER_DEV,
                        "error" => $result_lxc["message"],
                        "worker_dest_ip" => $destIp
                    ]
                ]);
                return [
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $name,
                    "error" => true,
                    "message" => $result_lxc["message"],
                    "options" => $baseOptions + ["error" => $result_lxc["message"]],
                ];
            }

            $this->logger->info("Remote LXC creation successfull of OS " . $name . " to Worker " . $destIp, InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $name,
                "elapsed_s" => round(microtime(true) - $start, 2),
                "options" => [
                    "state" => InstanceActionMessage::ACTION_COPY2WORKER_DEV,
                    "worker_dest_ip" => $destIp
                ]
            ]);

            return [
                "state" => InstanceStateMessage::STATE_OS_COPIED,
                "uuid" => $name,
                "error" => false,
                "message" => "OK",
                "options" => $baseOptions,
            ];
        } finally {
            ssh2_disconnect($connection);
        }
    }

    /**
     * Copy a file from the front server to this worker over HTTP(S)
     * The worker downloads the file from the front web server
     * (`https://{front}/uploads/{iso|images}/{filename}`)
     *
     * @param string $descriptor JSON containing file information
     * @return array Result array with state, uuid, and options
     */
    public function copyFromFront(string $descriptor): array
    {
        $message_array = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);
        if (!is_array($message_array)) {
            $message_array = [];
        }

        $filename       = (string) ($message_array["filename"] ?? "");
        $workerIp       = $message_array["worker_ip"] ?? $this->front_ip;
        $userId         = $message_array["user_id"] ?? null;
        $fileType       = strtolower((string) ($message_array["file_type"] ?? "image"));
        // Optional keys added by the new front (ignored when absent): the
        // worker echoes them back in the ack so the front can match the
        // worker_file line by reference_id/revision.
        $referenceId    = $message_array["reference_id"] ?? null;
        $revision       = $message_array["revision"] ?? null;
        $expectedSize   = isset($message_array["expected_size"]) ? (int) $message_array["expected_size"] : null;
        $expectedSha256 = isset($message_array["sha256"]) && $message_array["sha256"] !== "" ? (string) $message_array["sha256"] : null;

        $this->logger->debug(
            "[InstanceManager:copyFromFront]::Copy process from front: " . $descriptor,
            InstanceLogMessage::SCOPE_PRIVATE
        );

        $this->logger->info(
            "Receive request to copy file " . $filename .
            " from front " . $this->front_ip . " to worker " . $workerIp,
            InstanceLogMessage::SCOPE_PUBLIC,
            [
                'instance' => $filename,
                "uuid" => $filename,
                "options" => [
                    "state" => InstanceActionMessage::ACTION_COPYFROMFRONT,
                    "front_ip" => $this->front_ip,
                    "worker_ip" => $workerIp
                ]
            ]
        );

        // Common ack options, echoed back in the answer (success or error):
        // the front must always get a message, with enough keys to locate
        // the worker_file line.
        $baseOptions = [
            "state" => InstanceActionMessage::ACTION_COPYFROMFRONT,
            'worker_ip' => $workerIp,
            'user_id' => $userId,
            'file_type' => $fileType,
            'filename' => $filename,
        ];
        if ($referenceId !== null) {
            $baseOptions["reference_id"] = $referenceId;
        }
        if ($revision !== null) {
            $baseOptions["revision"] = $revision;
        }

        $errorResult = function (string $message) use ($baseOptions, $filename) {
            $this->logger->error(
                "Failed to copy file from front: " . $message,
                InstanceLogMessage::SCOPE_PUBLIC,
                [
                    'instance' => $filename,
                ]
            );
            return [
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $filename,
                "error" => true,
                "message" => $message,
                "options" => $baseOptions + ["error" => $message],
            ];
        };

        // Input validation : a bad name must never reach a shell command or a path
        if (!in_array($fileType, ["image", "iso"], true)) {
            return $errorResult("invalid file_type: {$fileType}");
        }
        $allowedExtensions = $fileType === "iso" ? ['iso'] : ['qcow2', 'img', 'raw', 'ova'];
        if (!$this->isValidReferenceName($filename, $allowedExtensions)) {
            return $errorResult("invalid filename: {$filename}");
        }

        // The file is pulled over HTTP(S) from the front web server, exactly
        // like the images and ISOs downloaded at device start. The download is
        // streamed to "<name>.part" (never held in PHP memory), resumed with
        // HTTP Range, verified (size/hash) and atomically renamed.
        try {
            $dirName   = $fileType === "iso" ? "iso" : "images";
            $local_file = $this->kernel->getProjectDir() . "/{$dirName}/" . $filename;
            $url        = "https://" . $this->front_ip . "/uploads/" . $dirName . "/" . $filename;

            $info = $this->download_file_streaming($url, $local_file, $expectedSize, $expectedSha256, $filename);

            $this->logger->info(
                "File successfully copied from front to worker",
                InstanceLogMessage::SCOPE_PUBLIC,
                [
                    'instance' => $filename,
                    "uuid" => $filename
                ]
            );

            $options = $baseOptions + [
                'local_path' => $local_file,
                'size' => $info['size'],
            ];
            if ($info['sha256'] !== null) {
                $options['sha256'] = $info['sha256'];
            }

            $result = [
                "state" => InstanceStateMessage::STATE_FILE_COPIED,
                "uuid" => $filename,
                "error" => false,
                "message" => "File copied successfully",
                "options" => $options,
            ];

        } catch (\Throwable $e) {
            // Catch every throwable so the state message always carries the
            // file name and the initiating user, instead of falling back to
            // the empty uuid of the action message.
            $result = $errorResult($e->getMessage());
        }

        $this->logger->debug(
            "[InstanceManager:copyFromFront]::Return value at end of this function:",
            InstanceLogMessage::SCOPE_PRIVATE,
            $result
        );

        return $result;
    }

    /**
     * Destroy a remote LXC
     *
     * @param resource $connection from a authenticated ssh connexion
     * @param string $os_imagename
     * @throws ProcessFailedException When a process failed to run.
     */
    public function Destroy_Remote_LXC($connection,$Worker_Dest_IP,$os_imagename) {
        $options = [
            "state" => InstanceActionMessage::ACTION_COPY2WORKER_DEV,
            'worker_dest_ip' => $Worker_Dest_IP
        ];

        // Idempotent: nothing to do when the container is already gone
        $res = $this->remoteExec($connection, 'sudo lxc-ls -1 2>/dev/null');
        $containers = $res['success'] ? array_filter(array_map('trim', explode("\n", $res['output']))) : [];
        if (!in_array($os_imagename, $containers, true)) {
            $this->logger->debug("LXC container " . $os_imagename . " already absent on " . $Worker_Dest_IP, InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $os_imagename,
                "options" => $options
            ]);
            return array("state" => InstanceStateMessage::STATE_OS_DELETED,
                "uuid" => $os_imagename,
                'error' => false,
                "options" => $options
                );
        }

        $this->logger->info("Destroy a remote LXC container " . $os_imagename . " on " . $Worker_Dest_IP, InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $os_imagename
        ]);

        $res = $this->remoteExec($connection, 'sudo /usr/bin/lxc-destroy -f -n ' . escapeshellarg($os_imagename));
        if (!$res['success']) {
            $message = $res['output'] !== '' ? $res['output'] : 'lxc-destroy failed';
            $this->logger->error("Error in remote LXC container destruction ! ", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $os_imagename,
                "options" => [
                    "state" => InstanceActionMessage::ACTION_COPY2WORKER_DEV,
                    'error' => $message,
                    'worker_dest_ip' => $Worker_Dest_IP
                            ]
                    ]);

            return array("state" => InstanceStateMessage::STATE_ERROR,
                            "uuid" => $os_imagename,
                            'error' => true,
                            "message" => $message,
                            "options" => [
                                "state" => InstanceActionMessage::ACTION_COPY2WORKER_DEV,
                                'worker_dest_ip' => $Worker_Dest_IP,
                                'error' => $message
                            ]
                        );
        }

        $this->logger->debug("LXC container " . $os_imagename . " destroyed on " . $Worker_Dest_IP, InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $os_imagename
        ]);

        return array("state" => InstanceStateMessage::STATE_OS_DELETED,
            "uuid" => $os_imagename,
            'error' => false,
            "options" => $options
            );
    }

   /**
     * Create a remote LXC
     *
     * @param string $ssh_user The user of the other worker
     * @param string $Worker_Dest_IP
     * @param string $os_imagename
     * @throws ProcessFailedException When a process failed to run.
     */
    public function Create_Remote_LXC($connection,$Worker_Dest_IP,$os_imagename,$ssh_user,$privateKeyFile) {
        $options = [
            "state" => InstanceActionMessage::ACTION_COPY2WORKER_DEV,
            'worker_dest_ip' => $Worker_Dest_IP
        ];

        $fail = function (string $message) use ($os_imagename, $options, $connection, $Worker_Dest_IP) {
            $this->logger->error("Error in remote LXC container creation ! " . $message, InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $os_imagename,
                'error' => true,
                "options" => [
                    "state" => InstanceActionMessage::ACTION_COPY2WORKER_DEV,
                    'error' => $message,
                    'worker_dest_ip' => $Worker_Dest_IP
                ]
            ]);
            return [
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $os_imagename,
                "error" => true,
                "message" => $message,
                "options" => $options + ['error' => $message]
            ];
        };

        // 1. Create an empty container on the destination
        $res = $this->remoteExec($connection, 'sudo /usr/bin/lxc-create -n ' . escapeshellarg($os_imagename) . ' -t none');
        if (!$res['success']) {
            // Best effort: lxc-create may have left a partial skeleton
            // behind before failing; do not leave it for the next run.
            $this->Destroy_Remote_LXC($connection, $Worker_Dest_IP, $os_imagename);
            return $fail($res['output'] !== '' ? $res['output'] : 'lxc-create failed');
        }

        // The empty container has been created on the destination: any later
        // failure must leave no partial container behind.
        $cleanup = function () use ($connection, $Worker_Dest_IP, $os_imagename) {
            $this->Destroy_Remote_LXC($connection, $Worker_Dest_IP, $os_imagename);
        };

        $res = $this->remoteExec($connection, 'sudo chown root:remotelabz-worker ' . escapeshellarg("/var/lib/lxc/{$os_imagename}") . ' -R');
        if (!$res['success']) {
            $cleanup();
            return $fail('chown of the new container failed: ' . $res['output']);
        }

        // 2. Pack the template locally (array Process: no shell interpolation)
        $tarFile = "/var/lib/lxc/{$os_imagename}.tgz";
        $removeLocalArchive = function () use ($tarFile, $os_imagename) {
            if (is_file($tarFile)) {
                if (@unlink($tarFile)) {
                    $this->logger->debug("[InstanceManager:Create_Remote_LXC]::Local archive {$tarFile} removed", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $os_imagename,
                    ]);
                } else {
                    $this->logger->warning("[InstanceManager:Create_Remote_LXC]::Failed to remove local archive {$tarFile}", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $os_imagename,
                    ]);
                }
            }
        };
        $command = [
            'tar', 'czf', $tarFile, '-C', '/var/lib/lxc/', $os_imagename
        ];

        $this->logger->debug("[InstanceManager:Create_Remote_LXC]::Creating LXC container backup.", InstanceLogMessage::SCOPE_PRIVATE, [
            "command" => implode(' ', $command)
        ]);

        $process = new Process($command);
        $process->setTimeout(600);
        try {
            $process->mustRun();
        } catch (ProcessFailedException $exception) {
            $this->logger->error("Failed LXC container backup creation", InstanceLogMessage::SCOPE_PUBLIC, [
                'error' => $exception->getMessage(),
                'instance' => $os_imagename
            ]);
            $cleanup();
            $removeLocalArchive();
            return $fail('tar backup of the template failed: ' . $exception->getMessage());
        }

        // 3. Send the archive to the destination
        $this->logger->info("Send {$tarFile} file via rsync to {$Worker_Dest_IP}:{$tarFile}", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $os_imagename,
            'uuid' => $os_imagename,
            'worker_dest_ip' => $Worker_Dest_IP,
        ]);

        $ssh_options = '-o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o BatchMode=yes';
        $rsync_command = sprintf(
            'sudo rsync -az --partial -e "ssh -i %s %s" %s %s:%s',
            escapeshellarg($privateKeyFile),
            $ssh_options,
            escapeshellarg($tarFile),
            escapeshellarg($ssh_user . '@' . $Worker_Dest_IP),
            escapeshellarg($tarFile)
        );
        $rsync_process = Process::fromShellCommandline($rsync_command);
        $rsync_process->setTimeout(3600);
        try {
            $rsync_process->run(function ($type, $buffer) use ($os_imagename) {
                $this->logger->debug("[InstanceManager:Create_Remote_LXC]::RSYNC: " . $buffer, InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $os_imagename,
                ]);
            });
            if (!$rsync_process->isSuccessful()) {
                throw new ProcessFailedException($rsync_process);
            }
        } catch (ProcessTimedOutException $exception) {
            $this->logger->error("RSYNC of the LXC template timed out", InstanceLogMessage::SCOPE_PRIVATE, [
                'error' => $exception->getMessage(),
                'instance' => $os_imagename
            ]);
            $cleanup();
            $removeLocalArchive();
            return $fail('rsync of the LXC template timed out');
        } catch (ProcessFailedException $exception) {
            $message = trim($exception->getProcess()->getOutput() . $exception->getProcess()->getErrorOutput());
            $cleanup();
            $removeLocalArchive();
            return $fail('rsync of the LXC template failed: ' . $message);
        }

        $this->logger->debug("[InstanceManager:Create_Remote_LXC]::Copy {$tarFile} finished", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $os_imagename,
        ]);

        // The source archive is no longer needed once it has been sent.
        $removeLocalArchive();

        // 4. Extract on the destination, then drop the archive
        $res = $this->remoteExec($connection, 'sudo tar xzf ' . escapeshellarg($tarFile) . ' -C /var/lib/lxc/');
        if (!$res['success']) {
            $this->remoteExec($connection, 'sudo rm -f ' . escapeshellarg($tarFile));
            $cleanup();
            return $fail('tar extraction on the destination failed: ' . $res['output']);
        }

        $this->remoteExec($connection, 'sudo rm -f ' . escapeshellarg($tarFile));

        // 5. Assign a fresh MAC address to the copied container
        $macAddr = $this->macgen();
        $configPath = "/var/lib/lxc/{$os_imagename}/config";
        $macLine = 'lxc.net.0.hwaddr = ' . $macAddr;
        $sedExpr = 's/^[[:space:]]*lxc\.net\.0\.hwaddr[[:space:]]*=.*/' . $macLine . '/';
        $updateConfigCmd =
            'if sudo grep -Eq ' . escapeshellarg('^[[:space:]]*lxc\.net\.0\.hwaddr[[:space:]]*=') . ' ' . escapeshellarg($configPath) . '; then '
            . 'sudo sed -i -e ' . escapeshellarg($sedExpr) . ' ' . escapeshellarg($configPath)
            . '; else echo ' . escapeshellarg($macLine) . ' | sudo tee -a ' . escapeshellarg($configPath) . ' >/dev/null'
            . '; fi';
        $res = $this->remoteExec($connection, $updateConfigCmd);
        if (!$res['success']) {
            $cleanup();
            return $fail('hwaddr update of the container config failed: ' . $res['output']);
        }

        $this->logger->info("Remote LXC template {$os_imagename} created on {$Worker_Dest_IP}", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $os_imagename,
            'worker_dest_ip' => $Worker_Dest_IP,
        ]);

        return [
            "state" => InstanceStateMessage::STATE_OS_COPIED,
            "uuid" => $os_imagename,
            "error" => false,
            "message" => "OK",
            "options" => $options
        ];
    }

    /**
     * Fonction pour exécuter une commande sur un serveur distant via SSH en utilisant une clé privée.
     *
     * @param string $host            L'adresse IP ou le nom de domaine du serveur distant.
     * @param int    $port            Le port SSH (par défaut 22).
     * @param string $username        Le nom d'utilisateur SSH.
     * @param string $privateKeyFile  Le chemin vers la clé privée.
     * @param string $publicKeyFile   Le chemin vers la clé publique (facultatif).
     * @return string|bool            Le résultat de la commande, ou false en cas d'échec.
     * @throws Exception              Lève une exception en cas d'échec de connexion ou d'exécution.
    */
    function ssh($host, $port, $username, $password, $publicKeyFile, $privateKeyFile) {
        $connection = ssh2_connect($host, $port);
        if (!$connection) {
            throw new Exception('Échec de la connexion au serveur distant.');
            return false;
        }
        $this->logger->debug("[InstanceManager:ssh]::Starting ssh connection", InstanceLogMessage::SCOPE_PRIVATE);

        try {
            // Authentification avec la clé privée
            $this->logger->debug("[InstanceManager:ssh]::Authentication with pubkey test; username:".$username." publicKeyFile:".$publicKeyFile." privateKeyFile:".$privateKeyFile,
                InstanceLogMessage::SCOPE_PRIVATE);
            if (ssh2_auth_pubkey_file($connection, $username, $publicKeyFile,$privateKeyFile)) {
                $this->logger->debug("[InstanceManager:ssh]::Authentication with pubkey successfull", InstanceLogMessage::SCOPE_PRIVATE);
                return $connection;
                }
                else {
                    $this->logger->debug("[InstanceManager:ssh]::Authentication with pubkey failed", InstanceLogMessage::SCOPE_PRIVATE);
                    throw new ErrorException('Authentication with pubkey failed');
                    return false;
                }
        }
        catch (ErrorException $e) {
            // Gestion de l'erreur
            // return $e->getMessage();
            $this->logger->debug("[InstanceManager:ssh]::Test with authentication password", InstanceLogMessage::SCOPE_PRIVATE);
            if (!ssh2_auth_password($connection, $username, $password)) {
                throw new ErrorException('SSH authentication with password failed');
                return false;
            } else {
                $this->logger->debug("[InstanceManager:ssh]::SSH authentication with password successfull", InstanceLogMessage::SCOPE_PRIVATE);
                return $connection;
            }
        }
    }

    /**
     * Fonction pour exécuter une commande sur un serveur distant via SSH en utilisant une clé privée.
     *
     * @param resource $connection    A connection authenticated
     * @param string $command         La commande à exécuter sur le serveur distant.
     * @return string|bool            Le résultat de la commande, ou false en cas d'échec.
     * @throws Exception              Lève une exception en cas d'échec de connexion ou d'exécution.
     */
    function executeRemoteCommand($connection, $command) {  

            // Exécution de la commande
            $stream = ssh2_exec($connection, $command);
            if (!$stream) {
                throw new Exception('Command execution failed');
            }

            // Gestion des flux de sortie
            stream_set_blocking($stream, true);
            $output = stream_get_contents($stream);
            fclose($stream); // Fermer le flux après l'exécution
            $this->logger->debug("[InstanceManager:executeRemoteCommand]::Remote execution of ".$command, InstanceLogMessage::SCOPE_PRIVATE);

            return false;
    }

    /**
     * Execute a command on a remote worker through an authenticated ssh2
     * connection and report the real exit status (unlike the legacy
     * executeRemoteCommand(), which always returns false).
     *
     * php-ssh2 exposes no API to read the exit status of an ssh2_exec
     * channel (ssh2_fetch_stream() only fetches substreams such as
     * STDERR), so the command is wrapped with a marker that echoes the
     * shell's $? back over the same stream.
     *
     * @param resource $connection from an authenticated ssh connexion
     * @param string $command      Command to run on the remote worker
     * @return array{success: bool, output: string}
     */
    private function remoteExec($connection, string $command): array
    {
        $marker = '__RLZ_RC__:';
        $wrapped = sprintf('%s; __rlz_rc__=$?; echo "%s$__rlz_rc__"', $command, $marker);

        $stream = ssh2_exec($connection, $wrapped);
        if (!$stream) {
            return ['success' => false, 'output' => 'ssh2_exec failed to start the command'];
        }

        $stderrStream = ssh2_fetch_stream($stream, SSH2_STREAM_STDERR);
        stream_set_blocking($stream, true);
        if ($stderrStream !== false) {
            stream_set_blocking($stderrStream, true);
        }
        $output = (string) stream_get_contents($stream);
        $stderr = $stderrStream !== false ? (string) stream_get_contents($stderrStream) : '';
        if ($stderrStream !== false) {
            fclose($stderrStream);
        }
        fclose($stream);

        $exitStatus = null;
        $lines = preg_split('/\r?\n/', rtrim($output));
        $last = end($lines);
        if ($last !== false && str_starts_with($last, $marker)) {
            $exitStatus = (int) substr($last, strlen($marker));
            array_pop($lines);
            $output = implode("\n", $lines);
        }

        $stderr = trim($stderr);
        $combinedOutput = trim(trim($output) . ($stderr !== '' ? "\n" . $stderr : ''));

        if ($exitStatus === null) {
            $this->logger->warning("[InstanceManager:remoteExec]::No exit status received from the remote shell: " . $command, InstanceLogMessage::SCOPE_PRIVATE);
            return ['success' => false, 'output' => $combinedOutput . ($combinedOutput !== '' ? ' ' : '') . '(no exit status received)'];
        }

        $this->logger->debug("[InstanceManager:remoteExec]::Remote command executed (exit status: " . $exitStatus . "): " . $command, InstanceLogMessage::SCOPE_PRIVATE);

        return [
            'success' => $exitStatus === 0,
            'output' => $combinedOutput,
        ];
    }

    /**
     * Run a single command on a remote worker over the SSH CLI, using the
     * same key/identity as the rsync copies.
     *
     * @return array{success: bool, output: string}
     */
    private function remoteSh(string $sshUser, string $host, string $privateKeyFile, string $remoteCommand, int $timeout = 60): array
    {
        $ssh_options = '-o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o BatchMode=yes';
        $command = sprintf(
            'ssh -i %s %s %s %s',
            escapeshellarg($privateKeyFile),
            $ssh_options,
            escapeshellarg($sshUser . '@' . $host),
            escapeshellarg($remoteCommand)
        );

        $process = Process::fromShellCommandline($command);
        $process->setTimeout($timeout);
        try {
            $process->mustRun();
            return ['success' => true, 'output' => trim($process->getOutput())];
        } catch (ProcessTimedOutException $e) {
            return ['success' => false, 'output' => "remote command timed out after {$timeout}s"];
        } catch (ProcessFailedException $e) {
            return ['success' => false, 'output' => trim($e->getProcess()->getOutput() . $e->getProcess()->getErrorOutput())];
        }
    }

    /**
     * Fonction pour exécuter une commande sur un serveur distant via SSH en utilisant une clé privée.
     *
     * @param resource $connexion
     * @param string $localDir   Le chemin local du fichier
     * @param string $remoteDir        Le chemin distant du fichier
     * @return string|bool            Le résultat de la commande, ou false en cas de succes
     * @throws Exception              Lève une exception en cas d'échec de connexion ou d'exécution.
     */
    function scp($connection, $localFile, $remoteFile,$Worker_Dest_IP) {
        $this->logger->debug("[InstanceManager:scp]::Send file ".$localFile." -> ".$remoteFile, InstanceLogMessage::SCOPE_PRIVATE);
        $this->logger->info("Send ".$localFile." file via scp to ".$Worker_Dest_IP.":".$remoteFile, InstanceLogMessage::SCOPE_PRIVATE,
            [
                'instance' => $localFile,
                'uuid' => $localFile,
            ]);
            
        $success=ssh2_scp_send($connection, $localFile, $remoteFile,0660); //  Returns true on success or false on failure. 
        
        try { if (!$success)
                throw new ErrorException('Send file impossible');
        }
        catch (ErrorException $e) {
            $this->logger->debug("[InstanceManager:scp]::Send failed for file ".$localFile." -> ".$remoteFile, InstanceLogMessage::SCOPE_PRIVATE);
            $this->logger->error("SCP Failed ".$localFile, InstanceLogMessage::SCOPE_PRIVATE,
                ['instance' => $localFile,
                'error' => true,
                "options" => [
                    "state" => InstanceActionMessage::ACTION_COPY2WORKER_DEV,
                    'error' => $e->getMessage(),
                    'worker_dest_ip' => $Worker_Dest_IP
                    ]
                ]);
        $result=$e->getMessage();
        }
        if ($success)
            return false;
        else return $result;
    }

    private function Create_And_Secure_OVS($labInstance) {
        try {
                $bridgeName = $labInstance['bridgeName'];
        } catch (ErrorException $e) {
            $this->logger->error("Bridge name is missing!", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $labInstance]);
            throw new BadDescriptorException($labInstance, "", 0, $e);
            $error=true;
        }

        // OVS

        if (!IPTools::networkInterfaceExists($bridgeName)) {
            OVS::bridgeAdd($bridgeName, true);
            $this->logger->info("Bridge doesn't exists. Creating bridge for lab instance.", InstanceLogMessage::SCOPE_PUBLIC, [
                'bridgeName' => $bridgeName,
                'instance' => $labInstance['uuid']
            ]);
        } else {
            $this->logger->debug("[InstanceManager:startDeviceInstance]::Bridge already exists. Skipping bridge creation for lab instance.", InstanceLogMessage::SCOPE_PUBLIC, [
                'bridgeName' => $bridgeName,
                'instance' => $labInstance['uuid']
            ]);
        }

        // OVS drops BPDUs by default: forward them so layer 2 protocols
        // (e.g. STP on a virtual switch) work inside the lab. Applied to
        // existing bridges too, so labs created before this setting get it.
        OVS::bridgeSetForwardBpdu($bridgeName);

        // Secure OVS
        $InternetInterface=$this->getParameter('app.network.lab.internet_interface');
        $VPNInterface=$this->getParameter('app.vpn.interface');
        
        $chaine_forward=$bridgeName."_forward";
        IPTables::create_chain($chaine_forward);
        
        $rule=Rule::create()
        ->setInInterface($bridgeName)
        ->setOutInterface($InternetInterface)
        ->setJump('ACCEPT');
        if (!IPTables::exists($chaine_forward,$rule)) {
            IPTables::append(
                $chaine_forward,
                $rule
            );
        }

        if ($VPNInterface != "localhost") {
            $rule=Rule::create()
            ->setInInterface($bridgeName)
            ->setOutInterface($VPNInterface)
            ->setJump('ACCEPT');
            if (!IPTables::exists($chaine_forward,$rule)) {
                IPTables::append(
                    $chaine_forward,
                    $rule
                );
            }

            $rule=Rule::create()
            ->setOutInterface($bridgeName)
            ->setInInterface($VPNInterface)
            ->setJump('ACCEPT');
            if (!IPTables::exists($chaine_forward,$rule)) {
                IPTables::append(
                    $chaine_forward,
                    $rule
                );
            }
        }
        
        $rule=Rule::create()
                ->setJump($chaine_forward);
        if (!IPTables::exists(IPTables::CHAIN_FORWARD,$rule)) {
            IPTables::append(
                IPTables::CHAIN_FORWARD,
                $rule
            );
        }

        $labNetwork = new Network($labInstance['network']['ip']['addr'], $labInstance['network']['netmask']['addr']);  
        $gateway = $labNetwork->getLastAddress();
        
        if (!IPTools::networkIPExists($bridgeName, $gateway)) {
            $this->logger->debug("Adding IP address to OVS bridge.", InstanceLogMessage::SCOPE_PRIVATE, [
                'bridge' => $bridgeName,
                'ip' => $gateway
            ]);
            IPTools::addrAdd($bridgeName, $gateway."/".$labInstance['network']['netmask']['addr']);
        }

        // Add iptables rules to disallow connexion to the gateway
        $chaine_input=$bridgeName."_input";
        IPTables::create_chain($chaine_input);
    
        $rule = Rule::create()
            ->setProtocol(Rule::PROTOCOL_TCP)
            ->setInInterface($bridgeName)
            ->setJump('DROP');
        if (!IPTables::exists($chaine_input,$rule)) {
            IPTables::append(
                $chaine_input,
                $rule
            );
        }

        $rule = Rule::create()
            ->setProtocol(Rule::PROTOCOL_UDP)
            ->setInInterface($bridgeName)
            ->setJump('DROP');
        if (!IPTables::exists($chaine_input,$rule)) {
            IPTables::append(
                $chaine_input,
                $rule
            );
        }

        $rule=Rule::create()
            ->setJump($chaine_input);
        if (!IPTables::exists(IPTables::CHAIN_INPUT,$rule)) {
            IPTables::append(
                IPTables::CHAIN_INPUT,
                $rule
            );
        }

        $this->logger->debug("[InstanceManager:startDeviceInstance]::OVS bridge set up.", InstanceLogMessage::SCOPE_PRIVATE, [
            'bridge' => $bridgeName
        ]);
        IPTools::linkSet($bridgeName, IPTools::LINK_SET_UP);
    }

    /**
     * Create a blank QEMU disk image
     * 
     * @param string $imageName The name of the image file to create
     * @param string $size The size of the disk (e.g., '10G', '500M')
     * @param string $uuid The UUID of the device instance
     * @throws ProcessFailedException When the process failed to run.
     * @return void
     */
    public function create_Blank_Disk(string $imageName, string $size, string $uuid): void {
        $imagePath = $this->kernel->getProjectDir() . "/images/" .basename($imageName);
        $filesystem = new Filesystem();

        if (!$filesystem->exists($imagePath)) {

            $this->logger->debug("[InstanceManager:create_Blank_Disk]::Creating blank disk image.", InstanceLogMessage::SCOPE_PRIVATE, [
                'imagePath' => $imagePath,
                'size' => $size . 'M',
                'instance' => $uuid
            ]);

            $command = [
                'qemu-img',
                'create',
                '-f',
                'qcow2',
                $imagePath,
                $size . "M"
            ];

            $this->logger->debug("[InstanceManager:create_Blank_Disk]::Executing command.", InstanceLogMessage::SCOPE_PRIVATE, [
                'command' => implode(' ', $command),
                'instance' => $uuid
            ]);

            $process = new Process($command);
            $process->setTimeout(600);
            
            try {
                $process->mustRun();
                
                $this->logger->info("Blank disk image created successfully.", InstanceLogMessage::SCOPE_PUBLIC, [
                    'image' => $imagePath . ".qcow2",
                    'size' => $size . 'G',
                    'instance' => $uuid
                ]);
                
            } catch (ProcessFailedException $exception) {
                $this->logger->error("[InstanceManager:create_Blank_Disk]::Failed to create blank disk image! " . $exception->getMessage(), InstanceLogMessage::SCOPE_PRIVATE, [
                    'image' => $imagePath,
                    'size' => $size,
                    'error' => $exception->getMessage(),
                    'instance' => $uuid
                ]);
                
                // Rethrow the exception pour que la fonction appelante la gère
                throw $exception;
            }
        }
        else {
            $this->logger->debug("[InstanceManager:create_Blank_Disk]::Blank disk already exist", InstanceLogMessage::SCOPE_PUBLIC, [
                    'image' => $imagePath,
                    'size' => $size . 'G',
                    'instance' => $uuid
                ]);
        }
    }

    private function download_image($deviceInstance,$image_src,$image_dst,$instancePath) {
        $download_ok = true;
        $filesystem = new Filesystem();

        // Check if image already exists in cache
        if (!$filesystem->exists($image_dst)) {
            $this->logger->info('[InstanceManager:download_image]::Remote image is not in cache. Try to downloading...', InstanceLogMessage::SCOPE_PUBLIC, [
                'image' => $image_src,
                'instance' => $deviceInstance['uuid']
            ]);

            // Determine URL source
            if (filter_var($image_src, FILTER_VALIDATE_URL)) {
                $url = $image_src;
            } else {
                // Upload from front
                $url = "https://" . $this->front_ip . "/uploads/images/" . basename($image_src);
            }

            $this->logger->debug('[InstanceManager:download_image]::Download image from url : ', InstanceLogMessage::SCOPE_PRIVATE, [
                'image' => $image_src,
                'url' => $url,
                'instance' => $deviceInstance['uuid']
            ]);

            // Download image
            $download_ok = $this->download_http_image($url, $deviceInstance['uuid'],"images");
        }

        if ($download_ok) {
            $img['destination'] = $instancePath . '/' . basename($image_src);
            $img['source'] = $this->kernel->getProjectDir() . "/images/" . basename($image_src);

            // Check if destination image exists
            if (!$filesystem->exists($img['destination'])) {
                $this->logger->info('[InstanceManager:download_image]::VM never started. Creating new image from source...', InstanceLogMessage::SCOPE_PUBLIC, [
                    'source' => $img['source'],
                    'destination' => $img['destination'],
                    'instance' => $deviceInstance['uuid']
                ]);

                if ($this->qemu_create_relative_img($img['source'], $img['destination'], $deviceInstance['uuid'])) {
                    $this->logger->info('[InstanceManager:download_image]::VM image created.', InstanceLogMessage::SCOPE_PUBLIC, [
                        'path' => $img['destination'],
                        'instance' => $deviceInstance['uuid']
                    ]);
                } else {
                    $this->logger->error('[InstanceManager:download_image]::VM image creation in error.', InstanceLogMessage:: SCOPE_PUBLIC, [
                        'path' => $img['destination'],
                        'instance' => $deviceInstance['uuid']
                    ]);
                    return array(
                        "state" => InstanceStateMessage::STATE_ERROR,
                        "uuid" => $deviceInstance['uuid'],
                        "options" => null
                    );
                }
            }
        }

        // Return result if download failed
        if (!$download_ok) {
            $this->logger->error("Download QEMU image in error !", InstanceLogMessage:: SCOPE_PUBLIC, [
                'instance' => $deviceInstance['uuid']
            ]);
            $this->qemu_delete($deviceInstance['uuid'], $image_dst);
            throw new \Exception("Qemu device download failed for UUID: " . $deviceInstance['uuid']);
        }

        return null;
    }

    /**
     * Return $result Example array(
     *     "state" => InstanceStateMessage::STATE_ERROR ou STATE_STARTED,
     *     "uuid" => $deviceInstance['uuid'],
     *     "options" => null)
     **/

    private function create_qemu_device($deviceInstance,$bridgeName,$instancePath,$sandbox) {

        $this->logger->debug("[InstanceManager:create_qemu_device]::Received deviceInstance parameter:".json_encode($deviceInstance, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)." []");

        $result=null;
        $image_src= $deviceInstance['device']['operatingSystem']['image'];
        /*$this->logger->info('QEMU vm is starting', InstanceLogMessage::SCOPE_PUBLIC, [
            "image" => $deviceInstance['device']['operatingSystem']['name'],
            'instance' => $deviceInstance['uuid']
        ]);
        */
        // Start qemu
        $image_dst=$this->kernel->getProjectDir() . "/images/" . basename($image_src);
        $iso_directory=$this->kernel->getProjectDir() . "/iso/";
        $img_rel_dst="";

        $parameters = [
            'system' => [],
            'smp' => ['-smp'],
            'network' => [],
            'local' => [],
            'usb' => [],
            'agent' => [],
            'access' => [],
            'uefi' => [],
            'cdrom' => [],
            'other_options' => []
        ];

        if (array_key_exists('bootWithIso', $deviceInstance) && $deviceInstance['bootWithIso']) {
            // Case to boot on ISO
            $this->logger->debug('[InstanceManager:create_qemu_device]::Boot on ISO', InstanceLogMessage::SCOPE_PRIVATE, [
                'iso_image' => $deviceInstance['isoFilename'],
                'instance' => $deviceInstance['uuid'],
                'OS_image_disk' => $deviceInstance['device']['operatingSystem']['image'],
                'OS_image_disk_size' => $deviceInstance['device']['operatingSystem']['flavorDisk']['disk']
            ]);
            
            $isoDst = $this->kernel->getProjectDir() . "/iso/" . basename($deviceInstance['isoFilename']);
                
            try {

                // TODO Verify when download failed
                $this->download_iso($deviceInstance['uuid'], $deviceInstance['isoFilename'], $isoDst);
                if (array_key_exists('cdrom_bus_type',$deviceInstance['device']) && $deviceInstance['device']['cdrom_bus_type'])
                    $cdrom_bus_type=strtolower($deviceInstance['device']['cdrom_bus_type']);
                else
                    $cdrom_bus_type='ide';

                array_push($parameters["cdrom"],'-boot','d','-drive','file='.$isoDst.',if='.$cdrom_bus_type.',media=cdrom');                
            } catch (\Exception $exception) {
                $this->logger->error("[InstanceManager:create_qemu_device]::Cannot start device without ISO file!", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $deviceInstance['uuid'],
                    'error' => $exception->getMessage()
                ]);
                
                return array(
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $deviceInstance['uuid'],
                    "options" => null
                );
            }

            try {
                // TODO : if blank disk exist or not, error or not ?
                $this->create_Blank_Disk(
                    $deviceInstance['device']['operatingSystem']['image'],
                    $deviceInstance['device']['operatingSystem']['flavorDisk']['disk'],
                    $deviceInstance['uuid']
                );
                
                $this->logger->debug('[InstanceManager:create_qemu_device]::Disk created', InstanceLogMessage::SCOPE_PRIVATE, [
                    'iso_image' => $deviceInstance['isoFilename'],
                    'instance' => $deviceInstance['uuid'],
                    'OS_image_disk' => $deviceInstance['device']['operatingSystem']['image'],
                    'OS_image_disk_size' => $deviceInstance['device']['operatingSystem']['flavorDisk']['disk']
                ]);
                
            } catch (ProcessFailedException $exception) {
                $this->logger->error("Creation new blank disk impossible!", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $deviceInstance['uuid'],
                    'exception' => $exception->getMessage()
                ]);
                
                return array(
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $deviceInstance['uuid'],
                    "options" => null
                );
            }
        
            $img_rel_dst=$instancePath."/".$deviceInstance['device']['operatingSystem']['image'];
            $filesystem = new Filesystem();
            if (!$filesystem->exists($img_rel_dst)) {
                if ($this->qemu_create_relative_img(
                        $image_dst,
                        $img_rel_dst,
                        $deviceInstance['uuid'])
                    ) {
                    $this->logger->info('VM image created.', InstanceLogMessage::SCOPE_PUBLIC, [
                            'path' => $img_rel_dst,
                            'instance' => $deviceInstance['uuid']
                        ]);
                    } else {
                        $this->logger->error('VM image creation in error.', InstanceLogMessage:: SCOPE_PUBLIC, [
                            'path' => $instancePath,
                            'instance' => $deviceInstance['uuid']
                        ]);
                        return array(
                            "state" => InstanceStateMessage::STATE_ERROR,
                            "uuid" => $deviceInstance['uuid'],
                            "options" => null
                        );
                    }
            } else {
                $this->logger->debug('[InstanceManager:create_qemu_device]::Relative image already exists (ISO boot)', InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid'],
                    'path' => $img_rel_dst
                ]);
            }
        } else {
            //Case not to boot on ISO
            $image_dst = $this->kernel->getProjectDir() . "/images/" . basename($image_src);
            $this->logger->debug('[InstanceManager:create_qemu_device]::Not boot on ISO', InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $deviceInstance['uuid'],
                'image_source' => $image_src,
                'image_destination' => $image_dst
            ]);

            if (!is_null($this->download_image($deviceInstance,$image_src,$image_dst,$instancePath))) {
                $this->logger->error("Download QEMU image in error !", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $deviceInstance['uuid']
                    ]);
                $this->qemu_delete($deviceInstance['uuid'],$image_dst);
                throw new \Exception("Qemu device download failed for UUID: " . $deviceInstance['uuid']);

                $result=array(
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "instance" => $deviceInstance['uuid'],
                    "options" => null
                );
                return $result;
            } else {
                $this->logger->debug('[InstanceManager:create_qemu_device]::Download ok. Image presents', InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid']
                ]);
                $img_rel_dst=$instancePath."/".basename($image_src);
                $filesystem = new Filesystem();
                if (!$filesystem->exists($img_rel_dst)) {
                    $this->qemu_create_relative_img(
                        $image_dst,
                        $img_rel_dst,
                        $deviceInstance['uuid']);
                    $this->logger->info('VM image created.', InstanceLogMessage::SCOPE_PUBLIC, [
                        'path' => $img_rel_dst,
                        'instance' => $deviceInstance['uuid']
                    ]);
                } else {
                    $this->logger->debug('[InstanceManager:create_qemu_device]::Relative image already exists', InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $deviceInstance['uuid']
                    ]);
                }
            }
        }

        array_push($parameters['system'],
                '-m',
                $deviceInstance['device']['flavor']['memory'],
                '-drive',
                'file='.$img_rel_dst.',if=virtio'
        );

        $this->logger->debug('[InstanceManager:create_qemu_device]::Will start qemu device', InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $deviceInstance['uuid'],
                        'OS_image_disk' => $parameters['system']
                    ]);
        // no error
        

        $smp_parameters=$deviceInstance['device']['nbCpu'];
        
        if ( array_key_exists('nbCore',$deviceInstance['device']) )
            $smp_parameters=$smp_parameters.',cores='.$deviceInstance['device']['nbCore'];

        if ( array_key_exists('nbThread',$deviceInstance['device']) )
            $smp_parameters=$smp_parameters.',threads='.$deviceInstance['device']['nbThread'];
        
        if ( array_key_exists('nbSocket',$deviceInstance['device']) )
            $smp_parameters=$smp_parameters.',sockets='.$deviceInstance['device']['nbSocket'];
        
        array_push($parameters['smp'],$smp_parameters);

        if ((array_key_exists('bios_type',$deviceInstance['device']) && strtolower($deviceInstance['device']['bios_type']) === 'uefi'))
            $parameters['uefi']=["-bios","/usr/share/ovmf/OVMF.fd"]; 

        if ((array_key_exists('other_options',$deviceInstance['device']))) {
            $parameters['other_options']=array($deviceInstance['device']['other_options']);
        }
        
        $networkSettings = self::resolveQemuNetworkSettings($deviceInstance['device'] ?? []);
        $networkCardType = $networkSettings['network_card_type'];
        $minimumNetworkInterfaces = $networkSettings['minimum_network_interfaces'];

        $this->logger->debug("[InstanceManager:create_qemu_device]::Network card settings", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $deviceInstance['uuid'],
            'network_card_type' => $networkCardType,
            'minimum_network_interfaces' => $minimumNetworkInterfaces
        ]);

        if (!empty($deviceInstance['networkInterfaceInstances'])) {
            foreach($deviceInstance['networkInterfaceInstances'] as $nic) {
                $nicTemplate = $nic['networkInterface'];
                $nicName = substr(str_replace(' ', '_', $nicTemplate['name']), 0, 6) . '-' . substr($nic['uuid'], 0, 8);
                $nicVlan = null;
                if (array_key_exists('vlan', $nicTemplate) && $nicTemplate['vlan'] > 0) {
                    $nicVlan = $nicTemplate['vlan'];
                }

                if (!IPTools::networkInterfaceExists($nicName)) {
                    IPTools::tuntapAdd($nicName, IPTools::TUNTAP_MODE_TAP);
                    $this->logger->debug("[InstanceManager:create_qemu_device]::Network interface created.", InstanceLogMessage::SCOPE_PRIVATE, [
                        'NIC' => $nicName
                    ]);
                }

                if (!OVS::ovsPortExists($bridgeName, $nicName)) {
                    $options = $nicVlan !== null 
                        ? ['vlan_mode=dot1q-tunnel', 'tag='.$nicVlan] 
                        : [];

                    OVS::portAdd($bridgeName, $nicName, true, $this->logger, ...$options);

                    //TCTools::addPacketLoss($nicName, 50.0,$this->logger);                
                    /*
                    $ovs_options=array(
                        "link_speed" => 100,
                        "duplex" => "full"
                    );
                    OVS::setInterface($nicName, $ovs_options);
                    $this->logger->debug("[InstanceManager:create_qemu_device]::Network interface added to OVS bridge.", InstanceLogMessage::SCOPE_PRIVATE, [
                        'NIC' => $nicName,
                        'bridge' => $bridgeName,
                        'options' => $ovs_options
                    ]);
                    */
                }
                IPTools::linkSet($nicName, IPTools::LINK_SET_UP);
                $this->logger->debug("[InstanceManager:create_qemu_device]::Network interface set up.", InstanceLogMessage::SCOPE_PRIVATE, [
                    'NIC' => $nicName
                ]);

                array_push($parameters['network'],'-device',$networkCardType.',netdev='.$nicName.',mac='.$nic['macAddress'],
                    '-netdev', 'tap,ifname='.$nicName.',id='.$nicName.',script=no');
            }
        } else {
            array_push($parameters['network'],'-net','none');
        }

        // Canal qemu-guest-agent : uniquement si le device a l'option qemu_agent.
        // Un socket Unix par instance. Le socket existe des le lancement de la VM,
        // mais l'agent doit etre present ET demarre dans l'invite : l'IP n'est donc
        // disponible qu'apres quelques dizaines de secondes (voir DeviceIpResolver
        // et le repli ARP / bail DHCP).
        // L'ordre du tableau $parameters est l'ordre des arguments QEMU : le
        // bucket 'agent' reste declare avant 'access' (controle VNC/console), meme
        // lorsqu'il est vide.
        if (!empty($deviceInstance['device']['qemu_agent'])) {
            $qgaDirectory = '/run/remotelabz';
            if (!is_dir($qgaDirectory)) {
                @mkdir($qgaDirectory, 0750, true);
            }
            $qgaSocket = $qgaDirectory . '/qga-' . $deviceInstance['uuid'] . '.sock';
            array_push(
                $parameters['agent'],
                '-chardev', 'socket,id=qga0,path=' . $qgaSocket . ',server=on,wait=off',
                '-device',  'virtio-serial-pci',
                '-device',  'virtserialport,chardev=qga0,name=org.qemu.guest_agent.0'
            );
        }

        $networkInterfaces = $deviceInstance['networkInterfaceInstances'] ?? [];
        $dummyParameters = self::buildDummyNetworkInterfaceParameters($deviceInstance, $networkCardType, $minimumNetworkInterfaces);

        if (!empty($dummyParameters)) {
            array_push($parameters['network'], ...$dummyParameters);

            $this->logger->debug("[InstanceManager:create_qemu_device]::Dummy network interfaces added to reach the minimum.", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $deviceInstance['uuid'],
                'minimum_network_interfaces' => $minimumNetworkInterfaces,
                'real_network_interfaces' => count($networkInterfaces),
                'dummy_network_interfaces' => max(0, $minimumNetworkInterfaces - count($networkInterfaces))
            ]);
        }
        
        array_push($parameters['local'], '-k', 'fr');
        array_push($parameters['local'],
            '-rtc', 'base=localtime,clock=host', // For qemu 3 compatible
            '-vga', 'qxl'
        );
        

        // Support USB QEMU : uniquement si le device a l'option usb_enabled.
        if (!empty($deviceInstance['device']['usb_enabled'])) {
            array_push($parameters['usb'],
                '-usb', '-device','usb-tablet,bus=usb-bus.0',
                '-device','usb-ehci,id=ehci'
            );
        }
        
        $result=$this->remote_access_start($deviceInstance,$sandbox);
        $this->logger->debug("[InstanceManager:create_qemu_device]::State after remote access wanted", InstanceLogMessage::SCOPE_PRIVATE, [
            'instance' => $deviceInstance['uuid'],
            'result-error' => $result["error"]
        ]);

        
        if ($result["error"]===false) {
            $access_param=$result["arg"];
            foreach ($access_param as $param) {
                array_push($parameters['access'],$param);
            //$this->logger->debug("param access:".$param);
            }
    
            $this->logger->debug("[InstanceManager:create_qemu_device]::Virtual machine will be start with these parameters", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $deviceInstance['uuid'],
                    'parameters' => $parameters
                    ]);

            $cpuHost = !empty($deviceInstance['device']['cpu_host']);
            $qemu_start_return=$this->qemu_start($parameters,$deviceInstance['uuid'],$cpuHost);
            if ($qemu_start_return===0) {
                $this->logger->info("Virtual machine started successfully", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $deviceInstance['uuid']
                    ]);
                
                $result=array(
                    "state" => InstanceStateMessage::STATE_STARTED,
                    "uuid" => $deviceInstance['uuid'],
                    "options" => null
                    );
            }

            elseif ($qemu_start_return===2) {
                $this->logger->error("[InstanceManager:create_qemu_device]::Virtual machine QEMU doesn't start !", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $deviceInstance['uuid']
                    ]);
                $result=array(
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $deviceInstance['uuid'],
                    "options" => null
                );
            }
            else { // return 1, already started
                $this->logger->debug("[InstanceManager:create_qemu_device]::Already started", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $deviceInstance['uuid']
                    ]);
                
                $result=array(
                    "state" => InstanceStateMessage::STATE_STARTED,
                    "uuid" => $deviceInstance['uuid'],
                    "options" => [ "state" => "already_running"]
                    );
            }

        } else {
            $this->logger->error("Remote access process doesn't start correctly !", InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $deviceInstance['uuid']
            ]);
            $result=array(
                "state" => InstanceStateMessage::STATE_ERROR,
                "uuid" => $deviceInstance['uuid'],
                "options" => null
            );
        }

        return $result;
    }

    /**
     * Return $result Example array(
     *     "state" => InstanceStateMessage::STATE_ERROR ou STATE_STARTED,
     *     "uuid" => $deviceInstance['uuid'],
     *     "options" => null)
     **/
    private function create_lxc_device($deviceInstance,$bridgeName,$labNetwork,$gateway,$sandbox,$instancePath) {
        $uuid=$deviceInstance['uuid'];
        $lxc_is_already_running=$this->lxc_is_running($uuid);
        if (  $lxc_is_already_running === false ) {
            $this->logger->info('LXC container is starting', InstanceLogMessage::SCOPE_PUBLIC, [
                "image" => $deviceInstance['device']['operatingSystem']['name'],
                'instance' => $deviceInstance['uuid']
            ]);
        }
        $error=false;
        if (!$this->lxc_exist($uuid)) {
            //$this->lxc_clone("Service",$uuid);
            if (!$this->lxc_exist($deviceInstance['device']['operatingSystem']['image'])) {
                if ( array_key_exists("release",$deviceInstance['device']['operatingSystem']) && array_key_exists("version",$deviceInstance['device']['operatingSystem'])) {
                    $this->lxc_create($deviceInstance['device']['operatingSystem']['image'], strtolower($deviceInstance['device']['operatingSystem']['release']), $deviceInstance['device']['operatingSystem']['version']);
                }
                else {     
                    $this->logger->info("Error in LXC creation, no release and version defined ",InstanceLogMessage::SCOPE_PUBLIC,[
                        'instance' => $deviceInstance['uuid']
                    ]);
                    throw new \Exception("Error in LXC creation, no release and version defined " . $deviceInstance['uuid']);

                    $result=array(
                        "state" => InstanceStateMessage::STATE_ERROR,
                        "uuid" => $deviceInstance['uuid'],
                        "options" => null
                    );
                    $error=true;
                }
            }
            
            // Setup disk BEFORE cloning to ensure data is present during mount
            $this->lxc_setup_disk($uuid, $deviceInstance, $instancePath);
            
            if (!$this->lxc_clone(basename($deviceInstance['device']['operatingSystem']['image']),$uuid)){
                $this->logger->info("New device created successfully",InstanceLogMessage::SCOPE_PUBLIC,[
                    'instance' => $deviceInstance['uuid']
                ]);
                $result=array(
                    "state" => InstanceStateMessage::STATE_STARTED,
                    "uuid" => $deviceInstance['uuid'],
                    "options" => null
                );
            }
            else {
                $this->logger->info("Error in LXC clone process",InstanceLogMessage::SCOPE_PUBLIC,[
                    'instance' => $deviceInstance['uuid']
                ]);
                throw new \Exception("Error in LXC clone process:" . $deviceInstance['uuid']);

                $result=array(
                    "state" => InstanceStateMessage::STATE_ERROR,
                    "uuid" => $deviceInstance['uuid'],
                    "options" => null
                );
                $error=true;
            }
        }
        if (!$error) {
            //Return the last IP - 1 to address the LXC service container
            //$ip_addr=new IP(long2ip(ip2long($labNetwork->getIp()) + (pow(2, 32 - $labNetwork->getCidrNetmask()) - 3)));
            
            //$this->build_template($uuid,$instancePath,'template.txt',$bridgeName,$ip_addr,$gateway);
            /*$mask="24";
            $this->lxc_create_network($uuid,$bridgeName,$ip_addr,$gateway,$mask);
            */
            $first_ip=$labNetwork->getFirstAddress();
            $last_ip=long2ip(ip2long($labNetwork->getLastAddress())-1);
            $end_range=long2ip(ip2long($labNetwork->getLastAddress())-2);
            $lxc_is_running_return=$this->lxc_is_running($uuid);
            if (!$lxc_is_running_return) {
                $this->logger->info("This device can be configured on network:".$labNetwork. " with the gateway ".$gateway, InstanceLogMessage::SCOPE_PUBLIC, [
                'instance' => $deviceInstance['uuid']
                ]);
            }
            $org_file='template.txt';
            if ($deviceInstance["device"]["operatingSystem"]["name"] === "Service") {                
                $ip_addr=long2ip(ip2long($labNetwork->getLastAddress())-1);
                $org_file='template.txt';
                $netmask=$labNetwork->getNetmask();
                $this->lxc_add_dhcp_dnsmasq(basename($deviceInstance["device"]["operatingSystem"]["image"]),$uuid,$first_ip,$end_range,$netmask,$labNetwork->getLastAddress());
            }
            else {
                $ip_addr=$first_ip;
                $org_file='template-noip.txt';
            }

            if ($sandbox)
                $org_file='template.txt';

            $cpu_number=$deviceInstance["device"]["nbCpu"];
            $this->build_template($uuid,$instancePath,$org_file,$bridgeName,$ip_addr,$deviceInstance["networkInterfaceInstances"],$gateway,$sandbox,$deviceInstance['device']['flavor']['memory'],$cpu_number);

            // Copy the generated template as LXC config so that lxc-stop and lxc-info
            // can find the container definition after restart.
            $templatePath = $instancePath . '/' . $org_file . '-new';
            $destConfigPath = "/var/lib/lxc/{$uuid}/config";

            $command = [
                'cp',
                $templatePath,
                $destConfigPath
            ];

            $process = new Process($command);
            try {
                $process->mustRun();
                $this->logger->debug("[InstanceManager:create_lxc_device]::Template copied to LXC config", InstanceLogMessage::SCOPE_PRIVATE, [
                    "source" => $templatePath,
                    "destination" => $destConfigPath
                ]);
            } catch (ProcessFailedException $exception) {
                $this->logger->error("Copying template to LXC config failed: " . $exception->getMessage(), InstanceLogMessage::SCOPE_PRIVATE, [
                   "instance" => $uuid
                ]);
            }


            foreach($deviceInstance['networkInterfaceInstances'] as $nic) {
                //OVS::setInterface($nic["networkInterface"]["uuid"],array("tag" => $nic["vlan"]));
            }

            $result=$this->lxc_start($uuid,$instancePath.'/'.$org_file.'-new');

            if ($result["state"] === InstanceStateMessage::STATE_STARTED ) {
                    if ( $lxc_is_already_running === false ) {   
                        $this->logger->info("LXC container started successfully", InstanceLogMessage::SCOPE_PUBLIC, [
                            'instance' => $deviceInstance['uuid']
                        ]);
                    }
                OVS::portList($bridgeName,$this->logger);
                if ($deviceInstance["device"]["operatingSystem"]["name"] === "Service") {
                    $this->logger->info("LXC container is configured with IP:".$ip_addr, InstanceLogMessage::SCOPE_PUBLIC, [
                        'instance' => $deviceInstance['uuid']
                        ]);
                }

                if ($this->remote_access_start($deviceInstance,$sandbox)["error"]===false) {
                    if ( $lxc_is_already_running === false ) {   
                        $this->logger->info("Remote access process started", InstanceLogMessage::SCOPE_PUBLIC, [
                            'instance' => $deviceInstance['uuid']
                            ]);
                    }

                } else {
                    $this->logger->error("Remote access process failed", InstanceLogMessage::SCOPE_PUBLIC, [
                        'instance' => $deviceInstance['uuid']
                        ]);
                    throw new \Exception("Remote access process failed: " . $deviceInstance['uuid']);

                    $result=array(
                        "state" => InstanceStateMessage::STATE_ERROR,
                        "uuid" => $deviceInstance['uuid'],
                        "options" => null
                    );
                }

            } else { //LXC doesn't start
                $this->logger->error("LXC container not started. Error", InstanceLogMessage::SCOPE_PUBLIC, [
                    'instance' => $deviceInstance['uuid']
                    ]);
                throw new \Exception("LXC container not started: " . $deviceInstance['uuid']);

                $result=array("state" => InstanceStateMessage::STATE_ERROR,
                    "uuid"=>$deviceInstance['uuid'],
                    "options" => null);
            }
        }
        $this->logger->debug("[InstanceManager:create_lxc_device]::return value", InstanceLogMessage::SCOPE_PRIVATE, [
                'return' => $result
                ]);

        return $result;
    }


    /**
     * Download an ISO into the local cache.
     *
     * @param string      $uuid            For logging
     * @param string      $isoSource       External URL or front-uploaded file name
     * @param string      $destination     Final local path
     * @param int|null    $expectedSize    Expected size in bytes, when known
     * @param string|null $expectedSha256  Expected SHA-256, when known
     *
     * Idempotent: a final file already present is accepted as-is unless the
     * expected size/hash prove it is corrupt. The download itself uses the
     * streaming/.part/Range mechanism of download_file_streaming(), so an
     * interrupted download is resumed and the file is only published under
     * its final name once complete and verified.
     *
     * @throws \Exception When the download cannot be completed
     */
    private function download_iso($uuid, $isoSource, $destination, ?int $expectedSize = null, ?string $expectedSha256 = null) {
        $isoFilename = basename($isoSource);

        $url = filter_var($isoSource, FILTER_VALIDATE_URL)
            ? $isoSource
            : "https://{$this->front_ip}/uploads/iso/{$isoFilename}";

        if (is_file($destination)) {
            $this->logger->debug('[InstanceManager:download_iso]::ISO file already exists in cache, verifying it.', InstanceLogMessage::SCOPE_PRIVATE, [
                'iso'      => $isoFilename,
                'path'     => $destination,
                'instance' => $uuid,
            ]);
        } else {
            $this->logger->info('[InstanceManager:download_iso]::ISO file is not in cache. Downloading...', InstanceLogMessage::SCOPE_PUBLIC, [
                'iso'       => $isoFilename,
                'isoSource' => $url,
                'path'      => $destination,
                'instance'  => $uuid,
            ]);
        }

        try {
            $info = $this->download_file_streaming($url, $destination, $expectedSize, $expectedSha256, $uuid);
        } catch (\Throwable $e) {
            $this->logger->error('[InstanceManager:download_iso]::Download ISO file failed: ' . $e->getMessage(), InstanceLogMessage::SCOPE_PUBLIC, [
                'iso'      => $isoFilename,
                'url'      => $url,
                'instance' => $uuid,
            ]);

            throw new \Exception("[InstanceManager:download_iso]::ISO download failed for device: " . $uuid);
        }

        $this->logger->info('[InstanceManager:download_iso]::ISO file downloaded successfully.', InstanceLogMessage::SCOPE_PUBLIC, [
            'iso'         => $isoFilename,
            'path'        => $destination,
            'instance'    => $uuid,
            'final_size'  => $info['size'],
        ]);
    }

    /**
     * Download (or resume) a file using HTTP Range requests, writing
     * directly to the .part file (the content is never held in PHP memory).
     *
     * @param string $url          Source URL
     * @param string $partialPath  Local path for the .part file
     * @param int    $offset       Byte offset to resume from (0 = fresh start)
     * @param string $uuid         For logging
     * @return bool True when the .part holds the whole file (success or
     *              "already complete" via HTTP 416), false to retry
     */
    private function download_with_range(string $url, string $partialPath, int $offset, string $uuid): bool {
        $headers = [];

        if ($offset > 0) {
            $headers[] = "Range: bytes={$offset}-";
        }

        $lastLogBytes = 0;

        // The front is reached through its internal IP, which is not present
        // in its web server certificate: skip SSL verification for it, but
        // verify it for any other (external) URL.
        $verifySsl = (strpos($url, $this->front_ip) === false);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER   => false,
            CURLOPT_FOLLOWLOCATION   => true,
            CURLOPT_MAXREDIRS        => 5,
            CURLOPT_FAILONERROR      => true,
            CURLOPT_SSL_VERIFYPEER   => $verifySsl,
            CURLOPT_SSL_VERIFYHOST   => $verifySsl ? 2 : 0,
            CURLOPT_CONNECTTIMEOUT   => 30,
            // No fixed total timeout: a multi-GB file must not be bound to a
            // constant window. A stalled transfer is aborted by the low-speed
            // limit instead.
            CURLOPT_LOW_SPEED_LIMIT  => 10240,        // 10 KB/s minimum speed
            CURLOPT_LOW_SPEED_TIME   => 120,          // abort if under limit for 120s
            CURLOPT_TCP_NODELAY       => true,
            CURLOPT_BUFFERSIZE       => 65536,        // 64 KB buffer (default is 16 KB)
            // Progress callback
            CURLOPT_NOPROGRESS   => false,
            CURLOPT_PROGRESSFUNCTION  => function ($downloadSize, $downloaded, $uploadSize, $uploaded) use (&$lastLogBytes, $url, $partialPath, $offset, $uuid) {
                $totalSize = $downloadSize > 0 ? $downloadSize : null;
                $progressBytes = $offset + $downloaded;

                // Log every 10 MB or at 100% completion
                if ($downloaded > 0) {
                    $shouldLog = false;

                    if ($totalSize === 0) {
                        $shouldLog = ($downloaded - $lastLogBytes >= 10 * 1024 * 1024);
                    } elseif ($downloaded >= $downloadSize) {
                        $shouldLog = true;
                    } else {
                        $shouldLog = ($downloaded - $lastLogBytes >= 10 * 1024 * 1024);
                    }

                    if ($shouldLog) {
                        $lastLogBytes = $downloaded;
                        $progressPct = $totalSize ? round(($downloaded / $downloadSize) * 100, 1) : '???';
                        $downloadedMB = round($progressBytes / (1024 * 1024), 2);
                        $totalMB = round($totalSize / (1024 * 1024), 2);

                        $this->logger->debug('[InstanceManager:download_with_range]::Download progress.', InstanceLogMessage::SCOPE_PRIVATE, [
                            'url'        => $url,
                            'instance'   => $uuid,
                            'progress'   => $progressPct . '%',
                            'downloaded' => $downloadedMB . ' MB',
                            'total'      => $totalMB . ' MB',
                            'offset'     => $offset > 0 ? $offset . ' bytes (resume)' : '0 (fresh)',
                        ]);
                    }
                }
            },
        ]);

        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        // Open file in append mode if resuming, write mode otherwise
        $mode = $offset > 0 ? 'ab' : 'wb';
        $fp   = fopen($partialPath, $mode);

        if ($fp === false) {
            $this->logger->error('[InstanceManager:download_with_range]::Cannot open partial file for writing.', InstanceLogMessage::SCOPE_PRIVATE, [
                'path'     => $partialPath,
                'instance' => $uuid,
            ]);
            curl_close($ch);
            return false;
        }

        curl_setopt($ch, CURLOPT_FILE, $fp);

        $httpCode = 0;
        // Two passes at most: if the server answers 200 although a Range was
        // requested, it ignored the resume — the .part is truncated and the
        // file is re-downloaded from zero in this same call (never appended
        // after a full 200, the file would be corrupt).
        for ($pass = 0; $pass < 2; $pass++) {
            curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($httpCode === 200 && $offset > 0 && $pass === 0) {
                $this->logger->warning('[InstanceManager:download_with_range]::Server answered 200 although a Range was requested: re-downloading from zero.', InstanceLogMessage::SCOPE_PRIVATE, [
                    'url'      => $url,
                    'instance' => $uuid,
                ]);
                fclose($fp);
                $fp = fopen($partialPath, 'wb');
                if ($fp === false) {
                    curl_close($ch);
                    return false;
                }
                curl_setopt($ch, CURLOPT_FILE, $fp);
                curl_setopt($ch, CURLOPT_HTTPHEADER, []);
                $lastLogBytes = 0;
                continue;
            }
            break;
        }

        $error    = curl_error($ch);
        $totalDownloaded = curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);

        curl_close($ch);
        fclose($fp);

        // 416 "Range not satisfiable": the .part already holds every byte.
        // The caller verifies the final size (and hash) before publishing.
        if ($httpCode === 416) {
            $this->logger->debug('[InstanceManager:download_with_range]::HTTP 416: the partial file already covers the whole range.', InstanceLogMessage::SCOPE_PRIVATE, [
                'url'      => $url,
                'instance' => $uuid,
                'partial_size' => filesize($partialPath),
            ]);
            return true;
        }

        // 200 (fresh) or 206 (partial content / resume) are both valid
        if ($error || !in_array($httpCode, [200, 206], true)) {
            $this->logger->warning("[InstanceManager:download_with_range]::cURL failed. HTTP {$httpCode}: {$error}", InstanceLogMessage::SCOPE_PRIVATE, [
                'url'      => $url,
                'instance' => $uuid,
                'downloaded_bytes' => $totalDownloaded,
            ]);
            return false;
        }

        return true;
    }

    public function deleteISO(string $descriptor){
        $iso = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);
        if (!is_array($iso)) {
            $iso = [];
        }
        $this->logger->debug("[InstanceManager:deleteISO]::JSON received in deleteISO", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $iso]);

        $name = (string) ($iso["os_imagename"] ?? "");

        //No uuid because we have no instance in this function
        $options = array(
                    "iso_filename" => $name,
                    "state" => InstanceActionMessage::ACTION_DELETEISO,
                    "workerIP" => $iso["Worker_Dest_IP"] ?? null,
                    "user_id" => $iso["user_id"] ?? null
                    );

        // Input validation : a bad name must never reach a shell command or a path
        if (!$this->isValidReferenceName($name, ['iso'])) {
            $this->logger->error("[InstanceManager:deleteISO]::Invalid os_imagename", InstanceLogMessage::SCOPE_PRIVATE,
                ["instance" => $name]
            );
            return array("uuid"=>$name,"state"=>InstanceStateMessage::STATE_ERROR,
                "error" => true,
                "message" => "invalid os_imagename",
                "options" => $options + ["error" => "invalid os_imagename"]
                );
        }

        // Idempotent: Filesystem::remove() ignores missing files. The leftover
        // .part of an interrupted copy is cleaned up too.
        $filename_fullpath=$this->install_directory.'/iso/'.$name;
        $this->logger->debug("[InstanceManager:deleteISO]::Delete ISO file ", InstanceLogMessage::SCOPE_PRIVATE, ["filename" => $filename_fullpath]);
        (new Filesystem())->remove([$filename_fullpath, $filename_fullpath.'.part']);

        return array("uuid"=>$name,"state"=>InstanceStateMessage::STATE_ISO_DELETED ,
        "options" => $options
            );
    }

    /**
     * Rename an ISO reference file on this worker (ACTION_RENAMEISO).
     * Mirrors renameOS() for the ISO directory: the source must exist and the
     * destination must not (no silent overwrite).
     *
     * @return array("state","uuid","options")
     */
    public function renameISO(string $descriptor, int $id): array
    {
        $name_received = json_decode($descriptor, true, 4096, JSON_OBJECT_AS_ARRAY);
        if (!is_array($name_received)) {
            $name_received = [];
        }
        $this->logger->debug("JSON received in renameISO", InstanceLogMessage::SCOPE_PRIVATE, ["instance" => $name_received]);

        $source = (string) ($name_received['old_name'] ?? "");
        $destination = (string) ($name_received['new_name'] ?? "");

        $options = [
            "state" => InstanceActionMessage::ACTION_RENAMEISO,
            "old_name" => $source,
            "new_name" => $destination,
        ];

        $errorResult = function (string $message) use ($options, $id) {
            $this->logger->error("[InstanceManager:renameISO]::{$message}", InstanceLogMessage::SCOPE_PRIVATE, [
                'instance' => $options['new_name'],
                'old_name' => $options['old_name'],
                'new_name' => $options['new_name'],
            ]);
            return array("uuid" => $id, "state" => InstanceStateMessage::STATE_ERROR,
                "error" => true,
                "message" => $message,
                "options" => $options + ["error" => $message]
            );
        };

        // Input validation : a bad name must never reach a shell command or a path
        if (!$this->isValidReferenceName($source, ['iso']) || !$this->isValidReferenceName($destination, ['iso'])) {
            return $errorResult("invalid name");
        }

        $isoDir = $this->kernel->getProjectDir() . '/iso';
        $sourcePath = $isoDir . '/' . $source;
        $destinationPath = $isoDir . '/' . $destination;

        // The destination check comes first: PHP rename() would silently
        // overwrite an existing file, a collision must be refused.
        if (file_exists($destinationPath)) {
            return $errorResult("destination ISO already exists: {$destinationPath}");
        }
        if (!is_file($sourcePath)) {
            return $errorResult("source ISO not found: {$sourcePath}");
        }

        $this->logger->info("[InstanceManager:renameISO]::Rename ISO from {$sourcePath} to {$destinationPath}", InstanceLogMessage::SCOPE_PRIVATE, ['instance' => $destination]);
        if (!rename($sourcePath, $destinationPath)) {
            return $errorResult("rename failed from {$sourcePath} to {$destinationPath}");
        }

        //No uuid because we have no instance in this function
        return array("uuid" => $id, "state" => InstanceStateMessage::STATE_RENAMED, "options" => null);
    }

    private function check_systemd_unit(string $unitName){   
        $check_cmd=[
            'systemctl',
            'is-active',
            $unitName
        ];

        $checkProcess = new Process($check_cmd);
        
        $this->logger->debug(
                    '[InstanceManager:ttyd_start]::ttyd service check if running',InstanceLogMessage::SCOPE_PRIVATE,
                    ['instance' => $unitName,
                    'command' => implode(' ', $check_cmd)
                    ]
                );
        
        $checkProcess->run();
        $status = trim($checkProcess->getOutput());
        return $status;
    }

    private function start_systemd_ttyd(string $uuid,string $unitName, $ttydCommand) {
        $status=$this->check_systemd_unit($unitName);
    
        $this->logger->debug("[InstanceManager:start_systemd_ttyd]::ttyd status ?", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $uuid,
                    'status' => $status
                ]);

        switch ($status) {
            case 'active':
                $this->logger->info(
                    'ttyd service already running',InstanceLogMessage::SCOPE_PRIVATE,
                    [   'instance' => $uuid,
                        'unit' => $unitName
                    ]
                );
                break;

            case 'inactive':
                $this->logger->debug(
                    '[InstanceManager:start_systemd_ttyd]::ttyd service not exist, will create it',InstanceLogMessage::SCOPE_PRIVATE,
                    [   'instance' => $uuid,
                        'unit' => $unitName,
                        'command' => implode(' ',$ttydCommand)
                    ]
                );
                $command = [
                    'systemd-run',
                    '--unit=' . $unitName,
                    '--description='.$unitName,
                    '--slice=remotelabz-worker-services.slice',
                    '--'
                ];

                $fullCommand = array_merge($command, $ttydCommand);
                $this->logger->debug("[InstanceManager:start_systemd_ttyd]::ttyd creation ", InstanceLogMessage::SCOPE_PRIVATE, [
                    "command" => implode(' ',$fullCommand)
                ]);

                $process = new Process($fullCommand);
                try {
                    $process->mustRun();
                }   catch (ProcessFailedException $exception) {
                    $error=true;
                    $this->logger->debug("[InstanceManager:start_systemd_ttyd]::ttyd error command", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $uuid,
                        'exception' => $exception
                    ]);
                }
            case 'activating':
            case 'failed':
                $this->logger->debug(
                    '[InstanceManager:start_systemd_ttyd]::Ttyd service exist but in failed',InstanceLogMessage::SCOPE_PRIVATE,
                    ['instance' => $uuid, 'unit' => $unitName]
                );
                $command = [
                    'systemctl', 'restart', $unitName
                ];

                $process = new Process($command);
                try {
                    $process->mustRun();
                }   catch (ProcessFailedException $exception) {
                    $error=true;
                    $this->logger->debug("[InstanceManager:start_systemd_ttyd]::Ttyd systemd restart command", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $uuid,
                        'exception' => $exception
                    ]);
                }
            break;
        }
    }

    private function stop_systemd_ttyd(string $uuid,string $unitName) {
        
        $status=$this->check_systemd_unit($unitName);

        $this->logger->debug("[InstanceManager:stop_systemd_ttyd]::Ttyd status ?", InstanceLogMessage::SCOPE_PRIVATE, [
                    'instance' => $uuid,
                    'status' => $status
                ]);

        switch ($status) {
            case 'active':
                $this->logger->info(
                    '[InstanceManager:stop_systemd_ttyd]::Ttyd service is running',InstanceLogMessage::SCOPE_PRIVATE,
                    [   'instance' => $uuid,
                        'unit' => $unitName
                    ]
                );

                $command = [
                    'systemctl',
                    'stop',
                    $unitName
                ];

                $process = new Process($command);
                try {
                    $process->mustRun();
                    $this->logger->info("Ttyd is stopped", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $uuid,
                        'unit' => $unitName

                    ]);
                }   catch (ProcessFailedException $exception) {
                    $error=true;
                    $this->logger->debug("[InstanceManager:stop_systemd_ttyd]::Ttyd error command", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $uuid,
                        'exception' => $exception
                    ]);
                }
                break;

            case 'inactive':
                $this->logger->debug(
                    '[InstanceManager:stop_systemd_ttyd]::Ttyd service not exist',InstanceLogMessage::SCOPE_PRIVATE,
                    [   'instance' => $uuid,
                        'unit' => $unitName
                    ]
                );
                break;
            case 'activating':
            case 'failed':
                $this->logger->debug(
                    '[InstanceManager:stop_systemd_ttyd]::Ttyd service exist but in failed',InstanceLogMessage::SCOPE_PRIVATE,
                    ['instance' => $uuid, 'unit' => $unitName]
                );
                $command = [
                    'systemctl', 'stop', $unitName
                ];

                $process = new Process($command);
                try {
                    $process->mustRun();
                }   catch (ProcessFailedException $exception) {
                    $error=true;
                    $this->logger->debug("[InstanceManager:stop_systemd_ttyd]::Ttyd systemd stop command", InstanceLogMessage::SCOPE_PRIVATE, [
                        'instance' => $uuid,
                        'exception' => $exception
                    ]);
                }
            break;
        }
    }

    private static function resolveQemuNetworkSettings(array $device): array
    {
        $hypervisor = is_array($device['hypervisor'] ?? null) && array_key_exists('name', $device['hypervisor'])
            ? $device['hypervisor']['name']
            : '';
        $isQemu = is_string($hypervisor) && strtolower($hypervisor) === 'qemu';

        return [
            'network_card_type' => $isQemu ? self::resolveNetworkCardType($device) : 'e1000',
            'minimum_network_interfaces' => $isQemu ? self::resolveMinimumNetworkInterfaces($device) : 0
        ];
    }

    private static function resolveNetworkCardType(array $device): string
    {
        if (!array_key_exists('network_card_type', $device) || !is_string($device['network_card_type'])) {
            return 'e1000';
        }

        $cardType = $device['network_card_type'];

        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $cardType)) {
            return 'e1000';
        }

        $cardType = strtolower($cardType);

        if (!in_array($cardType, self::QEMU_NETWORK_CARD_TYPES, true)) {
            return 'e1000';
        }

        return $cardType;
    }

    private static function resolveMinimumNetworkInterfaces(array $device): int
    {
        if (!array_key_exists('minimum_network_interfaces', $device) || !is_numeric($device['minimum_network_interfaces'])) {
            return 0;
        }

        return max(0, min(self::QEMU_MINIMUM_NETWORK_INTERFACES_MAX, (int) $device['minimum_network_interfaces']));
    }

    private static function buildDummyNetworkInterfaceParameters(array $deviceInstance, string $networkCardType, int $minimumNetworkInterfaces): array
    {
        $networkInterfaces = $deviceInstance['networkInterfaceInstances'] ?? [];
        $dummyCount = max(0, $minimumNetworkInterfaces - count($networkInterfaces));

        if ($dummyCount <= 0) {
            return [];
        }

        $usedMacAddresses = array();
        foreach ($networkInterfaces as $nic) {
            if (is_array($nic) && array_key_exists('macAddress', $nic)) {
                $usedMacAddresses[strtolower((string) $nic['macAddress'])] = true;
            }
        }

        $parameters = array();
        for ($k = 1; $k <= $dummyCount; $k++) {
            $dummyId = 'dummy' . $k;
            $dummyMac = self::generateDummyMac((string) ($deviceInstance['uuid'] ?? ''), $k, $usedMacAddresses);

            array_push($parameters, '-netdev', 'user,id=' . $dummyId);
            array_push($parameters, '-device', $networkCardType . ',netdev=' . $dummyId . ',mac=' . $dummyMac);
        }

        return $parameters;
    }

    private static function generateDummyMac(string $deviceUuid, int $index, array &$usedMacAddresses): string
    {
        $salt = 0;

        do {
            $hash = hash('sha256', $deviceUuid . '|' . $index . '|' . $salt);
            $mac = '52:54:00:' . substr($hash, 0, 2) . ':' . substr($hash, 2, 2) . ':' . substr($hash, 4, 2);
            $salt++;
        } while (isset($usedMacAddresses[$mac]));

        $usedMacAddresses[$mac] = true;

        return $mac;
    }
}