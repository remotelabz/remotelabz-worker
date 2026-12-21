<?php

namespace App\MessageHandler;

use Exception;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerAwareInterface;
use App\Service\Instance\InstanceManager;
use Remotelabz\Message\Message\InstanceStateMessage;
use Remotelabz\Message\Message\InstanceActionMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Process\Exception\ProcessFailedException;

#[AsMessageHandler]
class InstanceActionMessageHandler implements LoggerAwareInterface
{
    /**
     * Actions for which the front expects no InstanceStateMessage back : the network
     * work is done and nothing is sent, the front tracks isInternetConnected itself
     * (see docs/README-InternetConnexion.md §5.3).
     */
    private const ACTIONS_WITHOUT_STATE = [
        InstanceActionMessage::ACTION_CONNECT,
        InstanceActionMessage::ACTION_DISCONNECT,
    ];

    protected $instanceManager;
    private $logger;
    private $bus;

    public function __construct(
        InstanceManager $instanceManager,
        MessageBusInterface $bus,
        LoggerInterface $logger
    ) {
        $this->instanceManager = $instanceManager;
        $this->bus = $bus;
        $this->logger = $logger;
    }

    public function __invoke(InstanceActionMessage $message)
    {
        // The following generate an error on json param
        $message_array=json_decode($message->getContent(), true);
        //$this->logger->debug("[InstanceActionMessageHandler:__invoke]::Dispatching InstanceStateMessage ".json_encode(
            //$message_array, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)." []");

        $returnState = "";
        $instanceType = "";
        $ReturnArray = null;

        try {
            switch ($message->getAction()) {
                case InstanceActionMessage::ACTION_CREATE:
                    $instanceType = InstanceStateMessage::TYPE_LAB;
                    $ReturnArray=$this->instanceManager->createLabInstance($message->getContent(), $message->getUuid());
                    $returnState = InstanceStateMessage::STATE_CREATED;
                    break;

                case InstanceActionMessage::ACTION_DELETE:
                    $instanceType = InstanceStateMessage::TYPE_LAB;
                    //Add here a foreach to stop all instance device in the lab
                    $this->logger->debug("[InstanceActionMessageHandler:__invoke]::Delete action message received");  
                    $ReturnArray=$this->instanceManager->deleteLabInstance($message->getContent(), $message->getUuid());
                    $returnState = InstanceStateMessage::STATE_DELETED;
                    break;

                case InstanceActionMessage::ACTION_START:
                    $instanceType = InstanceStateMessage::TYPE_DEVICE;
                    if ($message_array["lab"]["virtuality"] == 1) {
                        if (strstr($message_array["lab"]["name"],"Sandbox_"))
                        {
                            $this->logger->debug("[InstanceActionMessageHandler:__invoke]::Start device from Sandbox detected");  
                            $from_sandbox=true;
                        }
                        else
                        {
                            $this->logger->debug("[InstanceActionMessageHandler:__invoke]::Start device from a classical lab");  
                            $from_sandbox=false;
                        }
                        $ReturnArray=$this->instanceManager->startDeviceInstance($message->getContent(), $message->getUuid(),$from_sandbox);
                    }
                    else {
                        $ReturnArray=$this->instanceManager->startRealDeviceInstance($message->getContent(), $message->getUuid());
                    }
                    
                    $returnState = $ReturnArray["state"] ?? null;
                    //ReturnArray has a state in $ReturnArray['state']
                    break;

                case InstanceActionMessage::ACTION_STOP:
                    $instanceType = InstanceStateMessage::TYPE_DEVICE;
                    $ReturnArray=$this->instanceManager->stopDeviceInstance($message->getContent(), $message->getUuid());
                    $returnState = InstanceStateMessage::STATE_STOPPED;
                    break;

                case InstanceActionMessage::ACTION_RESET:
                    $instanceType = InstanceStateMessage::TYPE_DEVICE;
                    $ReturnArray=$this->instanceManager->resetDeviceInstance($message->getContent(), $message->getUuid());
                    $returnState = $ReturnArray["state"];
                    break;
                
                case InstanceActionMessage::ACTION_CONNECT:
                    $this->instanceManager->connectToInternet($message->getContent());
                    return;

                case InstanceActionMessage::ACTION_DISCONNECT:
                    $this->instanceManager->disconnectFromInternet($message->getContent());
                    return;

                case InstanceActionMessage::ACTION_EXPORT_DEV:
                    $instanceType = InstanceStateMessage::TYPE_DEVICE;
                    $ReturnArray= $this->instanceManager->exportDeviceInstance($message->getContent(), $message->getUuid());
                    $returnState = $ReturnArray["state"];
                    break;

                case InstanceActionMessage::ACTION_EXPORT_LAB:
                    $instanceType = InstanceStateMessage::TYPE_LAB;
                    $ReturnArray= $this->instanceManager->exportLabInstance($message->getContent(), $message->getUuid());
                    $returnState = $ReturnArray["state"];
                    break;

                case InstanceActionMessage::ACTION_DELETEDEV:
                    $instanceType = InstanceStateMessage::TYPE_DEVICE;
                    $ReturnArray=$this->instanceManager->deleteDeviceInstance($message->getContent(), $message->getUuid());
                    $returnState = $ReturnArray['state'];
                    break;
                
                case InstanceActionMessage::ACTION_DELETEOS:
                    $instanceType = InstanceStateMessage::TYPE_DEVICE;
                    $ReturnArray=$this->instanceManager->deleteOS($message->getContent());
                    $returnState = InstanceStateMessage::STATE_OS_DELETED;
                    break;
                
                case InstanceActionMessage::ACTION_RENAMEOS:
                        $instanceType = InstanceStateMessage::TYPE_DEVICE;
                        $ReturnArray=$this->instanceManager->renameOS($message->getContent(),$message->getUuid());
                        $returnState = $ReturnArray['state'];
                        break;

                case InstanceActionMessage::ACTION_COPY2WORKER_DEV:
                        $instanceType = InstanceStateMessage::TYPE_DEVICE;
                        $ReturnArray=$this->instanceManager->copy2worker($message->getContent());
                        $returnState = $ReturnArray['state'];
                        break;

                case InstanceActionMessage::ACTION_COPYFROMFRONT:
                        $instanceType = InstanceStateMessage::TYPE_DEVICE;
                        $ReturnArray = $this->instanceManager->copyFromFront($message->getContent());
                        $returnState = $ReturnArray['state'];
                        break;

                case InstanceActionMessage::ACTION_DELETEISO:
                        $instanceType = InstanceStateMessage::TYPE_DEVICE;
                        $ReturnArray = $this->instanceManager->deleteISO($message->getContent());
                        $returnState = $ReturnArray['state'];
                        break;

                case InstanceActionMessage::ACTION_RENAMEISO:
                        $instanceType = InstanceStateMessage::TYPE_DEVICE;
                        $ReturnArray = $this->instanceManager->renameISO($message->getContent(), $message->getUuid());
                        $returnState = $ReturnArray['state'];
                        break;
            }
        } catch (ProcessFailedException $e) {
            $this->logger->critical(
                "Action \"" . $message->getAction() . "\" throwed an exception while executing a process.", [
                    "output" => $e->getProcess()->getErrorOutput(),
                    "process" => $e->getProcess()->getCommandLine(),
                    "instance" => $message->getUuid()
                ]);
            $returnState = InstanceStateMessage::STATE_ERROR;
            $ReturnArray=array("uuid"=>$message->getUuid(),"state"=>$returnState,
            "options"=> [
                "state" =>$message->getAction(),
                ]);
        } catch (Exception $e) {
            $this->logger->critical(
                "Action \"" . $message->getAction() . "\" throwed an exception.", [
                    "exception" => $e,
                    "message" => $e->getMessage(),
                    "instance" => $message->getUuid()
                ]);
            $returnState = InstanceStateMessage::STATE_ERROR;
            $ReturnArray=array("uuid"=>$message->getUuid(),"state"=>$returnState ,
            "options"=> [
                "state" =>$message->getAction(),
                ]);
        } catch (\Throwable $e) {
            // \Error / \TypeError are not caught above : an ACTION_* handler must never end
            // without sending an InstanceStateMessage (otherwise the front stays in "starting")
            $this->logger->critical(
                "Action \"" . $message->getAction() . "\" throwed a throwable.", [
                    "exception" => $e,
                    "message" => $e->getMessage(),
                    "instance" => $message->getUuid()
                ]);
            $returnState = InstanceStateMessage::STATE_ERROR;
            $ReturnArray=array("uuid"=>$message->getUuid(),"state"=>$returnState ,
            "options"=> [
                "state" =>$message->getAction(),
                ]);
        }

        // Defensive normalization : never build an InstanceStateMessage with a null state/uuid.
        // options defaults to [] (and not null) so an unfixed front does not hit
        // array_key_exists("state", null) on a fresh start (see docs/start-resync-state-started.md §4.3/§6.1)
        $returnState   = $returnState ?: ($ReturnArray["state"] ?? InstanceStateMessage::STATE_ERROR);
        $returnUuid    = $ReturnArray["uuid"]    ?? $message->getUuid();
        $returnOptions = $ReturnArray["options"] ?? [];

        if ($instanceType === "") {
            // CONNECT / DISCONNECT do the network work then reply nothing on purpose.
            // Any failure is already logged as critical by the catch blocks above :
            // do not report them as an "unknown action".
            if (in_array($message->getAction(), self::ACTIONS_WITHOUT_STATE, true)) {
                return;
            }

            $this->logger->critical(
                "Unknown action \"" . $message->getAction() . "\", no InstanceStateMessage can be sent.", [
                    "instance" => $message->getUuid()
                ]);
            return;
        }

        // send back state
        $this->logger->info("State " . $returnState . " send back to the front", [
            "uuid" => $message->getUuid()
        ]);
        
        if ((($message->getAction() === InstanceActionMessage::ACTION_EXPORT_DEV) || ($message->getAction() === InstanceActionMessage::ACTION_EXPORT_LAB)) && ($returnState === InstanceStateMessage::STATE_ERROR)) {
            $this->logger->debug("[InstanceActionMessageHandler:__invoke]::export and error");
        } /*else if ( (($message->getAction() === InstanceActionMessage::ACTION_COPY2WORKER_DEV)) && ($returnState === InstanceStateMessage::STATE_ERROR)) {
            $ReturnArray["options"] = array(
                "state" =>  InstanceActionMessage::ACTION_COPY2WORKER_DEV,
                "worker_dest_ip" => $ReturnArray["options"]["worker_dest_ip"],
                "error" => $ReturnArray["optionserror"]
                );
        }
        else if ($returnState === InstanceStateMessage::STATE_ERROR) {
            $ReturnArray["options"] = array(
                "state" =>  $message->getAction()
                );
        }*/

        //$this->logger->debug("[InstanceActionMessageHandler:__invoke]::Value of the ReturnArray before InstanceStateMessage ".$returnState." ".json_encode($ReturnArray));
        $this->logger->debug("[InstanceActionMessageHandler:__invoke]::Dispatching InstanceStateMessage", [
            "state" => $returnState,
            "uuid" => $returnUuid,
            "type" => $instanceType,
            "options" => $returnOptions
        ]);

        $instanceStateMessage = new InstanceStateMessage(
    		$instanceType,
    		$returnUuid,
    		$returnState,
    		$returnOptions
	);

	$this->bus->dispatch($instanceStateMessage);

    }

    public function setLogger(LoggerInterface $logger): void {
        $this->logger = $logger;
    }
}
